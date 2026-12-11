<?php
declare(strict_types=1);

namespace App\Service\Drive;

use Closure;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * @phpstan-type DriveRecord array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string}
 */
final class DriveClient
{
    private const IDENTITY = 'id,name,mimeType,parents,trashed,properties';
    private const FIELDS = self::IDENTITY . ',size,sha256Checksum,version';
    private const JSON_LIMIT = 262144;

    /** @param \Closure():void $admit Check for a stop before publishing a local result. */
    public function __construct(
        private readonly DriveSettings $settings,
        private readonly DriveHttp $http,
        private readonly DriveTokens $tokens,
        private readonly DriveFiles $files,
        private readonly Closure $admit,
    ) {
    }

    /** @return list<DriveRecord> */
    public function listPending(): array
    {
        $this->folder($this->settings->id('exchange_folder_id'));
        $folder = $this->settings->id('pending_folder_id');
        $this->folder($folder, $this->settings->id('exchange_folder_id'));
        $query = [
            'q' => "'$folder' in parents and trashed = false",
            'fields' => 'nextPageToken,incompleteSearch,files(' . self::FIELDS . ')',
            'pageSize' => 100,
            'includeItemsFromAllDrives' => 'true',
        ];
        $files = [];
        $seen = [];
        $maxPages = $this->settings->maxPages();
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $this->json($this->get(DriveHttp::API, $query, self::JSON_LIMIT));
            $batch = $result['files'] ?? null;
            if (!is_array($batch) || !array_is_list($batch) || ($result['incompleteSearch'] ?? false) !== false) {
                throw new DriveFailure('remote_response');
            }
            foreach ($batch as $metadata) {
                $id = is_array($metadata) ? ($metadata['id'] ?? null) : null;
                if (!is_string($id) || !DriveSettings::validId($id) || isset($files[$id])) {
                    throw new DriveFailure('remote_response');
                }
                if ($this->settings->isFolderId($id) || $this->fixed($id) !== null) {
                    throw new DriveFailure('target');
                }
                $files[$id] = $this->record($metadata, $id);
            }
            if (!array_key_exists('nextPageToken', $result)) {
                return array_values($files);
            }
            $token = $result['nextPageToken'];
            if (!is_string($token) || $token === '' || strlen($token) > 4096 || isset($seen[$token])) {
                throw new DriveFailure('remote_response');
            }
            $seen[$token] = true;
            $query['pageToken'] = $token;
        }
        throw new DriveFailure('page_limit');
    }

    /** @return DriveRecord */
    public function metadata(string $id): array
    {
        $this->checkFolders($id);

        return $this->fetchRecord($id);
    }

    /** @return DriveRecord */
    public function download(string $id, string $name, bool $pendingOnly = false): array
    {
        $this->files->validateName($name);
        if ($pendingOnly && $this->fixed($id) !== null) {
            throw new DriveFailure('target');
        }
        [$record, $file] = $this->verified($this->metadata($id));
        try {
            ($this->admit)();
            $this->files->publish($name, $file);

            return $record;
        } finally {
            fclose($file);
        }
    }

    /**
     * Read back a configured fixed file without staging a local copy or requesting write access.
     *
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect Inspect the verified contents.
     */
    public function inspectFixed(string $role, Closure $inspect): void
    {
        $this->inspectVerified($this->metadata($this->settings->writable($role)['id']), $inspect);
    }

    /**
     * @param \Closure(\Psr\Http\Message\StreamInterface):void|null $checkCurrent Check the current verified bytes.
     * @return array{file:DriveRecord,result:string}
     */
    public function update(
        string $role,
        bool $verifyOnly = false,
        ?string $localName = null,
        ?Closure $checkCurrent = null,
    ): array {
        $target = $this->settings->writable($role);
        $localName ??= $target['name'];
        $this->files->validateName($localName);
        $source = Utils::streamFor($this->files->snapshot($localName, $this->settings->maxBytes()));
        try {
            $hash = $this->digest($source);
            $before = $this->metadata($target['id']);
            if ($verifyOnly || hash_equals($hash, $before['sha256Checksum'])) {
                return [
                    'file' => $this->verifyUpdate($before, $hash),
                    'result' => $verifyOnly ? 'verified' : 'current',
                ];
            }
            if ($checkCurrent !== null) {
                $this->inspectVerified($before, $checkCurrent);
                if ($this->metadata($target['id']) !== $before) {
                    throw new DriveFailure('changed', retryable: true);
                }
            }
            $request = new Request(
                'PATCH',
                DriveHttp::uploadUrl($target['id']),
                ['Authorization' => $this->tokens->authorization(true), 'Content-Type' => $target['mime']],
                $source,
            );
            ($this->admit)();
            $this->http->requireVerificationTime();
            $ambiguous = false;
            try {
                $this->http->request($request, self::JSON_LIMIT)->getBody()->close();
            } catch (DriveFailure $failure) {
                if (!$failure->retryable && !in_array($failure->category, ['capacity', 'local_io'], true)) {
                    throw $failure;
                }
                $ambiguous = true;
            }
            try {
                $record = $this->verifyUpdate($this->fetchRecord($target['id']), $hash);
            } catch (DriveFailure $failure) {
                throw new DriveFailure($failure->category, updateUnconfirmed: true);
            }

            return ['file' => $record, 'result' => $ambiguous ? 'reconciled' : 'updated'];
        } finally {
            $source->close();
        }
    }

    /** Verify the environment and the folder chain before accessing a file. */
    private function checkFolders(string $id): void
    {
        if (!DriveSettings::validId($id) || $this->settings->isFolderId($id)) {
            throw new DriveFailure('target');
        }
        $exchange = $this->settings->id('exchange_folder_id');
        $this->folder($exchange);
        $parent = $this->fixed($id)['parent'] ?? $this->settings->id('pending_folder_id');
        $this->folder($parent, $exchange);
    }

    /** Check the identity of a configured Drive folder. */
    private function folder(string $id, ?string $parent = null): void
    {
        $metadata = $this->json($this->get(DriveHttp::API . '/' . $id, ['fields' => self::IDENTITY], self::JSON_LIMIT));
        $this->identity($metadata, $id, DriveSettings::FOLDER, $parent);
    }

    /** @return DriveRecord */
    private function fetchRecord(string $id): array
    {
        $metadata = $this->json($this->get(DriveHttp::API . '/' . $id, ['fields' => self::FIELDS], self::JSON_LIMIT));

        return $this->record($metadata, $id);
    }

    /**
     * @param mixed $metadata Decoded Drive file resource.
     * @return DriveRecord
     */
    private function record(mixed $metadata, string $id): array
    {
        if (!is_array($metadata)) {
            throw new DriveFailure('remote_response');
        }
        $target = $this->fixed($id);
        $mime = $target['mime'] ?? DriveSettings::ZIP;
        $parent = $target['parent'] ?? $this->settings->id('pending_folder_id');
        $this->identity($metadata, $id, $mime, $parent, $target['name'] ?? null);

        $size = $metadata['size'] ?? null;
        $hash = $metadata['sha256Checksum'] ?? null;
        $version = $metadata['version'] ?? null;
        if (
            !is_string($size) || !preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $size)
            || !is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/i', $hash)
            || !is_string($version) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $version)
        ) {
            throw new DriveFailure('remote_response');
        }
        if ((int)$size > $this->settings->maxBytes()) {
            throw new DriveFailure('capacity');
        }

        return [
            'id' => $id, 'mimeType' => $mime, 'size' => (int)$size,
            'sha256Checksum' => strtolower($hash), 'version' => $version,
        ];
    }

    /** @param array<mixed> $metadata Drive resource. */
    private function identity(array $metadata, string $id, string $mime, ?string $parent, ?string $name = null): void
    {
        if (
            ($metadata['id'] ?? null) !== $id || ($metadata['trashed'] ?? null) !== false
            || ($metadata['mimeType'] ?? null) !== $mime
            || ($parent !== null && ($metadata['parents'] ?? null) !== [$parent])
            || ($name !== null && ($metadata['name'] ?? null) !== $name)
        ) {
            throw new DriveFailure('target');
        }
        $properties = $metadata['properties'] ?? [];
        if (
            !is_array($properties) || (array_key_exists('workbooks_environment', $properties)
                && $properties['workbooks_environment'] !== $this->settings->environment)
        ) {
            throw new DriveFailure('environment');
        }
    }

    /** @return array{id:string,parent:string,name:string,mime:string}|null */
    private function fixed(string $id): ?array
    {
        foreach (['support', 'results'] as $role) {
            $target = $this->settings->writable($role);
            if ($id === $target['id']) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @param DriveRecord $record Metadata confirmed just before fetching the media.
     * @return array{DriveRecord,resource}
     */
    private function verified(array $record): array
    {
        $id = $record['id'];
        $response = $this->get(DriveHttp::API . '/' . $id, ['alt' => 'media'], $this->settings->maxBytes());
        $body = $response->getBody();
        try {
            if ($body->getSize() !== $record['size'] || !hash_equals($record['sha256Checksum'], $this->digest($body))) {
                throw new DriveFailure('integrity');
            }
            if ($this->fetchRecord($id) !== $record) {
                throw new DriveFailure('changed');
            }
            $file = $body->detach();
            if (!is_resource($file)) {
                throw new DriveFailure('local_io');
            }

            return [$record, $file];
        } finally {
            $body->close();
        }
    }

    /**
     * @param DriveRecord $record Metadata confirmed through the fixed file's folder chain.
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect Inspect the verified contents.
     */
    private function inspectVerified(array $record, Closure $inspect): void
    {
        [, $file] = $this->verified($record);
        $body = Utils::streamFor($file);
        try {
            $inspect($body);
        } finally {
            $body->close();
        }
    }

    /**
     * @param DriveRecord $record Current metadata for the fixed file.
     * @return DriveRecord
     */
    private function verifyUpdate(array $record, string $hash): array
    {
        [$record, $file] = $this->verified($record);
        fclose($file);
        if (!hash_equals($record['sha256Checksum'], $hash)) {
            throw new DriveFailure('integrity');
        }

        return $record;
    }

    /** Hash the entire stream in bounded chunks and rewind it for reuse. */
    private function digest(StreamInterface $body): string
    {
        $context = hash_init('sha256');
        try {
            $body->rewind();
            while (!$body->eof()) {
                hash_update($context, $body->read(65536));
            }
            $body->rewind();
        } catch (Throwable) {
            throw new DriveFailure('local_io');
        }

        return hash_final($context);
    }

    /** @param array<string,string|int> $query Drive request query. */
    private function get(string $url, array $query, int $limit): ResponseInterface
    {
        $request = new Request(
            'GET',
            $url . '?' . http_build_query($query + ['supportsAllDrives' => 'true'], '', '&', PHP_QUERY_RFC3986),
            ['Authorization' => $this->tokens->authorization(false)],
        );

        return $this->http->request($request, $limit);
    }

    /** @return array<mixed> */
    private function json(ResponseInterface $response): array
    {
        $body = $response->getBody();
        try {
            $value = json_decode((string)$body, true, 32);
            if (!is_array($value) || array_is_list($value)) {
                throw new DriveFailure('remote_response');
            }

            return $value;
        } finally {
            $body->close();
        }
    }
}
