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
 * @phpstan-type DriveRecord array{id:string,mimeType:string,size:int,sha256Checksum:string,version:string,attempt?:string,submitted_at?:string,run?:string}
 */
final class DriveClient
{
    private const IDENTITY = 'id,name,mimeType,parents,trashed,properties';
    private const FIELDS = self::IDENTITY . ',size,sha256Checksum,version,createdTime';
    private const JSON_LIMIT = 262144;
    private const AUT017_SUBMISSION = '~\Aaut017-([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})'
        . '-(completion|evidence)\.zip\z~';
    private const AUT018_SUBMISSION = '~\Aaut018-([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})-result\.zip\z~';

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
        $folder = $this->settings->id('pending_folder_id');

        return $this->listFiles($folder);
    }

    /**
     * @param array{parent:string,mime:string,name:string,pattern:string,principal:string}|null $target
     * @return ($aut017 is true ? list<array<string,mixed>> : list<DriveRecord>)
     */
    private function listFiles(string $folder, ?array $target = null, bool $aut017 = false, bool $exact = false): array
    {
        $this->folder($this->settings->id('exchange_folder_id'));
        $this->folder($folder, $this->settings->id('exchange_folder_id'));
        $filter = $target === null ? '' : ($exact || $target['pattern'] === '' ? " and name = '{$target['name']}'"
            : " and name contains '{$target['name']}'");
        $exactName = $exact ? ($target['name'] ?? null) : null;
        $query = [
            'q' => "'$folder' in parents and trashed = false" . $filter,
            'fields' => 'nextPageToken,incompleteSearch,files(' . self::FIELDS
                . ($target === null ? '' : ',owners(emailAddress),lastModifyingUser(emailAddress)') . ')',
            'pageSize' => 100,
            'includeItemsFromAllDrives' => 'true',
        ];
        $files = [];
        $ids = [];
        $seen = [];
        $maxPages = $this->settings->maxPages();
        for ($page = 0; $page < $maxPages; $page++) {
            $result = $this->json($this->get(DriveHttp::API, $query, self::JSON_LIMIT));
            $batch = $result['files'] ?? null;
            if (!is_array($batch) || !array_is_list($batch) || ($result['incompleteSearch'] ?? false) !== false) {
                throw new DriveFailure('remote_response');
            }
            foreach ($batch as $metadata) {
                if ($exactName !== null && ($metadata['name'] ?? null) !== $exactName) {
                    continue;
                }
                $id = is_array($metadata) ? ($metadata['id'] ?? null) : null;
                if (!is_string($id) || !DriveSettings::validId($id) || isset($ids[$id])) {
                    throw new DriveFailure('remote_response');
                }
                $ids[$id] = true;
                if ($this->settings->isFolderId($id) || $this->fixed($id) !== null) {
                    throw new DriveFailure('target');
                }
                if (
                    str_starts_with($target['pattern'] ?? '', '~^run-')
                    && !preg_match($target['pattern'], $metadata['name'] ?? '')
                ) {
                    continue;
                }
                if ($aut017 && $target !== null) {
                    $name = $metadata['name'] ?? null;
                    if (
                        !is_string($name) || !str_starts_with($name, $target['name'])
                        || !preg_match($target['pattern'], $name, $match)
                    ) {
                        continue;
                    }
                    $file = [
                        'id' => $id, 'name' => $name, 'request_uuid' => $match[1], 'role' => $match[2] ?? 'result',
                    ];
                    try {
                        $file += $this->queueRecord($metadata, $id, $target);
                    } catch (DriveFailure $error) {
                        $file['error'] = $error->category;
                    }
                    $files[$id] = $file;
                    continue;
                }
                $files[$id] = $target === null ? $this->record($metadata, $id)
                    : $this->queueRecord($metadata, $id, $target);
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

    /**
     * @param DriveRecord|null $expected Server-pinned file for a registered queue run.
     * @return DriveRecord
     */
    public function download(
        string $id,
        string $name,
        bool $pendingOnly = false,
        ?array $expected = null,
        ?string $queueRun = null,
    ): array {
        $this->files->validateName($name);
        if ($pendingOnly && $this->fixed($id) !== null) {
            throw new DriveFailure('target');
        }
        $fetch = $queueRun === null ? null : $this->queueFetcher($id, $queueRun, 'completion');
        $metadata = $fetch === null ? $this->metadata($id) : $fetch();
        if ($expected !== null && !self::matches($expected, $metadata)) {
            throw new DriveFailure('changed');
        }
        [$record, $file] = $this->verified($metadata, $fetch);
        try {
            ($this->admit)();
            $this->files->publish($name, $file);

            return $record;
        } finally {
            fclose($file);
        }
    }

    /** @return list<list<mixed>> Owner input from the one configured spreadsheet and range. */
    public function queueRows(): array
    {
        return $this->queueSnapshot()['rows'];
    }

    /** @return array{version:string,rows:list<list<mixed>>} */
    public function queueSnapshot(): array
    {
        $url = $this->settings->queueSheetUrl();
        $before = $this->sheetVersion(false);
        $response = $this->json($this->http->request(new Request('GET', $url, [
            'Authorization' => $this->tokens->authorization(false),
        ]), self::JSON_LIMIT));
        $rows = $response['values'] ?? null;
        if ($this->sheetVersion(false) !== $before) {
            throw new DriveFailure('changed', retryable: true);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new DriveFailure('remote_response');
        }

        return ['version' => $before, 'rows' => $rows];
    }

    /** @return array<string,mixed> */
    public function productionRows(?string $queueVersion = null): array
    {
        $before = $this->sheetVersion(false);
        if ($queueVersion !== null && $before !== $queueVersion) {
            throw new DriveFailure('changed', retryable: true);
        }
        $response = $this->json($this->http->request(new Request('GET', $this->settings->profilesSheetUrl(), [
            'Authorization' => $this->tokens->authorization(false),
        ]), 1048576));
        if ($this->sheetVersion(false) !== $before) {
            throw new DriveFailure('changed', retryable: true);
        }
        $ranges = $response['valueRanges'] ?? null;
        if (!is_array($ranges) || !array_is_list($ranges) || count($ranges) !== 2) {
            throw new DriveFailure('remote_response');
        }

        foreach (['Profiles', 'Allocations'] as $index => $title) {
            if (
                !is_array($ranges[$index] ?? null) || !is_string($ranges[$index]['range'] ?? null)
                || preg_match(
                    '/\\A\'?' . $title . '\'?![A-Z]+[0-9]+(?::[A-Z]+[0-9]+)?\\z/',
                    $ranges[$index]['range'] ?? '',
                ) !== 1
            ) {
                throw new DriveFailure('remote_response');
            }
        }

        return ['version' => $before, 'profiles' => $ranges[0]['values'] ?? [],
            'allocations' => $ranges[1]['values'] ?? []];
    }

    /** Check the owner, parent and effective server permissions before and after a Sheets read. */
    private function sheetVersion(bool $results): string
    {
        $id = $this->settings->id($results ? 'results_sheet_id' : 'queue_sheet_id');
        $parent = $this->settings->id('request_folder_id');
        $this->folder($this->settings->id('exchange_folder_id'));
        $this->folder($parent, $this->settings->id('exchange_folder_id'));
        $meta = $this->json($this->get(
            DriveHttp::API . '/' . $id,
            ['fields' => self::IDENTITY . ',version,owners(emailAddress),capabilities(canEdit)'],
            self::JSON_LIMIT,
        ));
        $this->identity($meta, $id, 'application/vnd.google-apps.spreadsheet', $parent);
        if (
            ($meta['owners'] ?? null) !== [['emailAddress' => $this->settings->id('queue_owner_email')]]
            || ($meta['capabilities']['canEdit'] ?? null) !== $results
        ) {
            throw new DriveFailure('queue_permission');
        }
        if (!is_string($meta['version'] ?? null) || !ctype_digit($meta['version'])) {
            throw new DriveFailure('remote_response');
        }

        return $meta['version'];
    }

    /**
     * Verify row identity and the whole previous projection before writing typed cells.
     * An uncertain response is reconciled against both immutable projections on retry.
     *
     * @param list<list<mixed>> $previous
     * @param list<list<mixed>> $next
     */
    public function syncResults(array $previous, array $next): void
    {
        $this->settings->resultsSheetUrl();
        $tab = (int)$this->settings->id('results_tab_id');
        $headers = ['Authorization' => $this->tokens->authorization(true, true), 'Content-Type' => 'application/json'];
        $limit = 8388608;
        $read = function () use ($headers, $tab, $limit): array {
            $before = $this->sheetVersion(true);
            $url = $this->settings->resultsSheetUrl();
            $response = $this->json($this->http->request(new Request('GET', $url, $headers), $limit));
            $sheet = $response['sheets'][0] ?? [];
            $data = $sheet['data'][0]['rowData'] ?? [];
            if (($sheet['properties']['sheetId'] ?? null) !== $tab) {
                throw new DriveFailure('sheet_tab_id');
            }
            if (($sheet['properties']['title'] ?? null) !== 'ResultsV2') {
                throw new DriveFailure('sheet_tab_title');
            }
            if (count($data) > 5001) {
                throw new DriveFailure('sheet_row_limit');
            }
            if ($before !== $this->sheetVersion(true)) {
                throw new DriveFailure('sheet_version_changed', true);
            }
            $rows = [];
            foreach ($data as $row) {
                $cells = [];
                foreach ($row['values'] ?? [] as $cell) {
                    $value = $cell['userEnteredValue'] ?? [];
                    if (array_diff_key($value, array_flip(['boolValue', 'stringValue', 'numberValue']))) {
                        throw new DriveFailure('sheet_value');
                    }
                    $number = $value['numberValue'] ?? null;
                    if ($number !== null && $number != (int)$number) {
                        throw new DriveFailure('sheet_value');
                    }
                    $cells[] = $value['boolValue'] ?? $value['stringValue'] ?? ($number === null ? '' : (int)$number);
                }
                $rows[] = array_pad($cells, 20, '');
            }

            return $rows;
        };
        $actual = $read();
        if ($actual === $next) {
            return;
        }
        if (count($next) > 5001) {
            throw new DriveFailure('sheet_row_limit');
        }
        if ($actual !== $previous) {
            throw new DriveFailure('sheet_conflict');
        }
        $rows = [];
        foreach ($next as $row) {
            $cells = [];
            foreach ($row as $value) {
                $type = is_bool($value) ? 'boolValue' : (is_int($value) ? 'numberValue' : 'stringValue');
                $cells[] = ['userEnteredValue' => [$type => $value]];
            }
            $rows[] = ['values' => $cells];
        }
        $body = json_encode(['requests' => [['updateCells' => [
            'start' => ['sheetId' => $tab, 'rowIndex' => 0, 'columnIndex' => 0],
            'rows' => $rows, 'fields' => 'userEnteredValue',
        ]]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($body) > $limit) {
            throw new DriveFailure('capacity');
        }
        $this->http->requireVerificationTime();
        try {
            $this->http->request(new Request('POST', $this->settings->resultsSheetUrl(true), $headers, $body), $limit);
        } catch (DriveFailure $failure) {
            throw new DriveFailure($failure->category, $failure->retryable, $failure->category === 'transport');
        }
        try {
            if ($read() !== $next) {
                throw new DriveFailure('sheet_readback');
            }
        } catch (DriveFailure $failure) {
            throw new DriveFailure($failure->category, $failure->retryable, true);
        }
    }

    /** @return list<array<string,mixed>> Complete inventory, including invalid and duplicate names. */
    public function listAut017(?string $request = null): array
    {
        $target = $this->aut017Target();
        if ($request !== null) {
            if (preg_match(self::AUT017_SUBMISSION, 'aut017-' . $request . '-evidence.zip') !== 1) {
                throw new DriveFailure('target');
            }
            $target['name'] .= $request . '-';
        }

        return $this->listFiles($target['parent'], $target, aut017: true);
    }

    /** @return list<array<string,mixed>> Inventory of the exact result filename for the active request. */
    public function listAut018Result(string $request): array
    {
        $name = "aut018-$request-result.zip";
        if (!preg_match(self::AUT018_SUBMISSION, $name)) {
            throw new DriveFailure('target');
        }
        $target = $this->aut017Target();
        $target['name'] = $name;
        $target['pattern'] = self::AUT018_SUBMISSION;

        return $this->listFiles($target['parent'], $target, aut017: true, exact: true);
    }

    /**
     * @param array<string,mixed> $expected Fully checked inventory record.
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect
     * @return DriveRecord
     */
    public function inspectAut017(array $expected, Closure $inspect): array
    {
        $target = $this->aut017Target();
        $id = $expected['id'];
        if (!DriveSettings::validId($id) || $this->settings->isFolderId($id) || $this->fixed($id) !== null) {
            throw new DriveFailure('target');
        }
        $single = preg_match(self::AUT018_SUBMISSION, $expected['name']) === 1;
        $role = $single ? 'result' : (str_ends_with($expected['name'], '-completion.zip') ? 'completion' : 'evidence');
        if ($single) {
            $target['pattern'] = self::AUT018_SUBMISSION;
        }
        $fetch = function () use ($id, $target, $expected, $role): array {
            $meta = $this->json($this->get(
                DriveHttp::API . '/' . $id,
                ['fields' => self::FIELDS . ',owners(emailAddress),lastModifyingUser(emailAddress)'],
                self::JSON_LIMIT,
            ));
            if (($meta['name'] ?? null) !== $expected['name']) {
                Aut017DriveCheck::reject('receipt-read', $role, $expected['version'], $meta['version'] ?? null, [
                    'name',
                ]);
            }

            return $this->queueRecord($meta, $id, $target) + [
                'name' => $meta['name'], 'parent' => $target['parent'], 'principal' => $target['principal'],
            ];
        };
        if ($single) {
            $current = [
                'id' => $id, 'name' => $expected['name'], 'version' => $expected['version'],
                'mimeType' => $expected['mimeType'], 'size' => $expected['size'],
                'sha256Checksum' => $expected['sha256Checksum'], 'parent' => $target['parent'],
                'principal' => $target['principal'],
            ];
        } else {
            $current = $fetch();
            Aut017DriveCheck::requireMatch('receipt-read', $role, $expected, $current, retryable: true);
        }
        [$observed, $file] = $this->verified($current, $fetch, $role, 'receipt-readback');
        $body = Utils::streamFor($file);
        try {
            $inspect($body);

            return $observed;
        } finally {
            $body->close();
        }
    }

    /** @return array{parent:string,mime:string,name:string,pattern:string,principal:string} */
    private function aut017Target(): array
    {
        $this->settings->requireAut017();

        return [
            'parent' => $this->settings->id('pending_folder_id'), 'mime' => DriveSettings::ZIP, 'name' => 'aut017-',
            'pattern' => self::AUT017_SUBMISSION, 'principal' => $this->settings->aut017Submitter(),
        ];
    }

    /** @return list<DriveRecord> */
    public function listQueueArtifacts(string $run, string $role, ?string $principal = null): array
    {
        $target = $this->queueTarget($run, $role, $principal);

        return $this->listFiles($target['parent'], $target);
    }

    /**
     * @param DriveRecord $expected
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect
     * @return DriveRecord
     */
    public function inspectQueueArtifact(
        array $expected,
        string $runId,
        string $role,
        Closure $inspect,
        ?string $principal = null,
    ): array {
        $fetch = $this->queueFetcher($expected['id'], $runId, $role, $principal);
        $current = $fetch();
        if (!self::matches($expected, $current)) {
            throw new DriveFailure('changed');
        }
        [$observed, $file] = $this->verified($current, $fetch);
        $body = Utils::streamFor($file);
        try {
            $inspect($body);

            return $observed;
        } finally {
            $body->close();
        }
    }

    /** @return \Closure():DriveRecord */
    private function queueFetcher(string $id, string $runId, string $role, ?string $principal = null): Closure
    {
        $target = $this->queueTarget($runId, $role, $principal);
        if (
            !DriveSettings::validId($id) || $this->settings->isFolderId($id) || $this->fixed($id) !== null
            || $id === $this->settings->id('queue_sheet_id')
        ) {
            throw new DriveFailure('target');
        }
        $this->folder($this->settings->id('exchange_folder_id'));
        $this->folder($target['parent'], $this->settings->id('exchange_folder_id'));

        return function () use ($id, $target): array {
            $meta = $this->json($this->get(
                DriveHttp::API . '/' . $id,
                ['fields' => self::FIELDS . ',owners(emailAddress),lastModifyingUser(emailAddress)'],
                self::JSON_LIMIT,
            ));

            return $this->queueRecord($meta, $id, $target);
        };
    }

    /** @return array{parent:string,mime:string,name:string,pattern:string,principal:string} */
    private function queueTarget(string $run, string $role, ?string $principal): array
    {
        $this->settings->requireQueue();
        $uuid = '[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}';
        if ($role === 'history' && $run === 'run') {
            return [
                'parent' => $this->settings->id('evidence_folder_id'),
                'name' => 'run-', 'mime' => DriveSettings::ZIP,
                'pattern' => '~^run-([a-f0-9]{32})-(' . $uuid . ')-evidence\.zip\z~',
                'principal' => $this->settings->id('queue_worker_email'),
            ];
        }
        if (!preg_match('~\Arun-[0-9a-f]{32}\z~', $run)) {
            throw new DriveFailure('target');
        }
        if (in_array($role, ['batch-evidence', 'batch-completion'], true)) {
            $evidence = $role === 'batch-evidence';
            $suffix = $evidence ? '-evidence' : '-completion';

            return [
                'parent' => $this->settings->id($evidence ? 'evidence_folder_id' : 'pending_folder_id'),
                'name' => $run . '-', 'mime' => DriveSettings::ZIP,
                'pattern' => '~^' . $run . '-(' . $uuid . ')' . $suffix . '\.zip\z~',
                'principal' => $this->settings->id('queue_worker_email'),
            ];
        }
        [$folder, $suffix, $mime] = match ($role) {
            'evidence' => ['evidence_folder_id', '-evidence.zip', DriveSettings::ZIP],
            'completion' => ['pending_folder_id', '-completion.zip', DriveSettings::ZIP],
            'processed' => ['processed_folder_id', '-completion.zip', DriveSettings::ZIP],
            'claim' => ['evidence_folder_id', '-claim-', DriveSettings::JSON],
            'observation' => ['evidence_folder_id', '-observation.json', DriveSettings::JSON],
            default => throw new DriveFailure('target'),
        };
        $name = $run . $suffix;
        if ($role === 'observation' && $principal === null) {
            throw new DriveFailure('target');
        }

        return [
            'parent' => $this->settings->id($folder), 'name' => $name, 'mime' => $mime,
            'pattern' => $role === 'claim' ? '~\A' . $name . 'work-[a-f0-9]{32}\.json\z~' : '',
            'principal' => $principal ?? $this->settings->id('queue_worker_email'),
        ];
    }

    /**
     * @param array<mixed> $meta
     * @param array{parent:string,mime:string,name:string,pattern:string,principal:string} $target
     * @return DriveRecord
     */
    private function queueRecord(array $meta, string $id, array $target): array
    {
        $principal = $target['principal'];
        if (
            ($meta['owners'] ?? null) !== [['emailAddress' => $principal]]
            || ($meta['lastModifyingUser']['emailAddress'] ?? null) !== $principal
        ) {
            throw new DriveFailure('queue_artifact_principal');
        }
        $name = $meta['name'] ?? null;
        if ($target['pattern'] !== '' && (!is_string($name) || preg_match($target['pattern'], $name) !== 1)) {
            throw new DriveFailure('target');
        }

        $file = $this->record($meta, $id, [
            'id' => $id, 'parent' => $target['parent'], 'mime' => $target['mime'],
            'name' => $target['pattern'] === '' ? $target['name'] : $name,
        ]);
        if (str_starts_with($target['pattern'], '~^run-') && preg_match($target['pattern'], $name, $matches)) {
            if (isset($matches[2])) {
                $file['run'] = 'run-' . $matches[1];
            }
            $file['attempt'] = $matches[2] ?? $matches[1];
            $file['submitted_at'] = $meta['createdTime'] ?? null;
        }

        return $file;
    }

    /**
     * Read back a configured fixed file without staging a local copy or requesting write access.
     *
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect Inspect the verified contents.
     * @param DriveRecord|null $expected
     * @return DriveRecord
     */
    public function inspectFixed(
        string $role,
        Closure $inspect,
        ?array $expected = null,
        ?string $stage = null,
    ): array {
        $record = $this->metadata($this->settings->writable($role)['id']);
        $stage ??= in_array($role, ['aut017-queue', 'aut017-requests'], true) ? 'fixed-read' : null;
        if ($expected !== null) {
            if ($stage !== null) {
                Aut017DriveCheck::requireMatch($stage, $role, $expected, $record);
            } elseif (!self::matches($expected, $record)) {
                throw new DriveFailure('changed');
            }
        }

        return $this->inspectVerified($record, $inspect, $stage !== null ? $role : null, $stage);
    }

    /**
     * @param \Closure(\Psr\Http\Message\StreamInterface):void|null $checkCurrent Check the current verified bytes.
     * @param DriveRecord|null $expectedBase
     * @param array{size:int,sha256Checksum:string}|null $expectedSource
     * @param (\Closure():void)|null $beforeWrite Recheck the route immediately before sending.
     * @return array{file:DriveRecord,result:string}
     */
    public function update(
        string $role,
        bool $verifyOnly = false,
        ?string $localName = null,
        ?Closure $checkCurrent = null,
        ?array $expectedBase = null,
        ?array $expectedSource = null,
        ?Closure $beforeWrite = null,
    ): array {
        $aut017 = in_array($role, ['aut017-queue', 'aut017-requests'], true);
        if ($aut017 && ($expectedBase === null || $beforeWrite === null)) {
            throw new DriveFailure('queue_managed');
        }
        if (in_array($role, ['queue', 'approved-input'], true) && !$verifyOnly && $expectedBase === null) {
            throw new DriveFailure('queue_managed');
        }
        $target = $this->settings->writable($role);
        $localName ??= $target['name'];
        $this->files->validateName($localName);
        $source = Utils::streamFor($this->files->snapshot($localName, $this->settings->maxBytes()));
        try {
            $hash = $this->digest($source);
            if (
                $expectedSource !== null
                && ($hash !== $expectedSource['sha256Checksum'] || $source->getSize() !== $expectedSource['size'])
            ) {
                throw new DriveFailure('integrity');
            }
            $before = $this->metadata($target['id']);
            if ($aut017 && $expectedBase !== null) {
                Aut017DriveCheck::requireMatch('update-base', $role, $expectedBase, $before, exactVersion: true);
            } elseif ($expectedBase !== null && !self::matches($expectedBase, $before)) {
                throw new DriveFailure('changed');
            }
            if ($verifyOnly || hash_equals($hash, $before['sha256Checksum'])) {
                return [
                    'file' => $this->verifyUpdate($before, $hash, $aut017 ? $role : null),
                    'result' => $verifyOnly ? 'verified' : 'current',
                ];
            }
            if ($checkCurrent !== null) {
                $checked = $this->inspectVerified($before, $checkCurrent);
                if (!self::matches($checked, $this->metadata($target['id']))) {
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
            $beforeWrite?->__invoke();
            if ($aut017) {
                Aut017DriveCheck::requireMatch(
                    'update-before-patch',
                    $role,
                    $before,
                    $this->fetchRecord($target['id']),
                    exactVersion: true,
                );
            }
            $this->http->requireVerificationTime();
            $writeFailure = null;
            try {
                $this->http->request($request, self::JSON_LIMIT)->getBody()->close();
            } catch (DriveFailure $failure) {
                if (!$failure->retryable && !in_array($failure->category, ['capacity', 'local_io'], true)) {
                    throw $failure;
                }
                $writeFailure = $failure;
            }
            try {
                [$record, $file] = $this->verified(
                    $this->fetchRecord($target['id']),
                    role: $aut017 ? $role : null,
                    stage: 'update-readback',
                );
                fclose($file);
                if (!hash_equals($record['sha256Checksum'], $hash)) {
                    if ($writeFailure !== null && $writeFailure->retryable && self::matches($before, $record)) {
                        throw $writeFailure;
                    }
                    throw new DriveFailure('integrity');
                }
                $identity = array_intersect_key($before, ['id' => true, 'mimeType' => true, 'version' => true]);
                if ($aut017) {
                    Aut017DriveCheck::requireMatch('update-readback', $role, $identity, $record);
                } elseif (!self::matches($identity, $record)) {
                    throw new DriveFailure('changed');
                }
            } catch (DriveFailure $failure) {
                throw new DriveFailure($failure->category, $failure->retryable, updateUnconfirmed: true);
            }

            return ['file' => $record, 'result' => $writeFailure !== null ? 'reconciled' : 'updated'];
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
     * @param array{id:string,parent:string,name:string,mime:string}|null $target
     * @return DriveRecord
     */
    private function record(mixed $metadata, string $id, ?array $target = null): array
    {
        if (!is_array($metadata)) {
            throw new DriveFailure('remote_response');
        }
        $target ??= $this->fixed($id);
        $mime = $target['mime'] ?? DriveSettings::ZIP;
        $parent = $target['parent'] ?? $this->settings->id('pending_folder_id');
        $this->identity($metadata, $id, $mime, $parent, $target['name'] ?? null);
        if (
            in_array($target['name'] ?? null, ['aut017-queue.json', 'aut017-requests.zip'], true)
            && ($metadata['properties']['workbooks_environment'] ?? null) !== $this->settings->environment
        ) {
            throw new DriveFailure('environment');
        }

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
        foreach ($this->settings->writableRoles() as $role) {
            $target = $this->settings->writable($role);
            if ($id === $target['id']) {
                return $target;
            }
        }

        return null;
    }

    /**
     * @param DriveRecord $record Metadata confirmed just before fetching the media.
     * @param (\Closure():DriveRecord)|null $fetch
     * @return array{DriveRecord,resource}
     */
    private function verified(
        array $record,
        ?Closure $fetch = null,
        ?string $role = null,
        string $stage = 'readback',
    ): array {
        $id = $record['id'];
        $response = $this->get(DriveHttp::API . '/' . $id, ['alt' => 'media'], $this->settings->maxBytes());
        $body = $response->getBody();
        try {
            $size = $body->getSize();
            if ($size !== $record['size'] || !hash_equals($record['sha256Checksum'], $this->digest($body))) {
                if ($role !== null) {
                    Aut017DriveCheck::reject(
                        $stage,
                        $role,
                        $record['version'],
                        null,
                        [$size !== $record['size'] ? 'size' : 'sha256Checksum'],
                        'integrity',
                    );
                }
                throw new DriveFailure('integrity');
            }
            $after = $fetch === null ? $this->fetchRecord($id) : $fetch();
            if ($role !== null) {
                Aut017DriveCheck::requireMatch($stage, $role, $record, $after, retryable: true);
            } elseif (!self::matches($record, $after)) {
                throw new DriveFailure('changed');
            }
            $file = $body->detach();
            if (!is_resource($file)) {
                throw new DriveFailure('local_io');
            }

            return [$after, $file];
        } finally {
            $body->close();
        }
    }

    /**
     * @param DriveRecord $record Metadata confirmed through the fixed file's folder chain.
     * @param \Closure(\Psr\Http\Message\StreamInterface):void $inspect Inspect the verified contents.
     * @return DriveRecord
     */
    private function inspectVerified(
        array $record,
        Closure $inspect,
        ?string $role = null,
        ?string $stage = null,
    ): array {
        [$observed, $file] = $this->verified($record, role: $role, stage: $stage ?? 'readback');
        $body = Utils::streamFor($file);
        try {
            $inspect($body);

            return $observed;
        } finally {
            $body->close();
        }
    }

    /**
     * @param DriveRecord $record Current metadata for the fixed file.
     * @return DriveRecord
     */
    private function verifyUpdate(array $record, string $hash, ?string $role = null): array
    {
        [$record, $file] = $this->verified($record, role: $role, stage: 'update-verify');
        fclose($file);
        if (!hash_equals($record['sha256Checksum'], $hash)) {
            throw new DriveFailure('integrity');
        }

        return $record;
    }

    /**
     * Compare a historical binary observation with current metadata. Callers must also verify bytes and identity.
     *
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $actual
     */
    public static function matches(array $expected, array $actual): bool
    {
        $base = $expected['version'] ?? null;
        $version = $actual['version'] ?? null;
        if (!is_string($version) || preg_match('/\A[1-9][0-9]*\z/', $version) !== 1) {
            return false;
        }
        if (
            $base !== null && (!is_string($base) || preg_match('/\A[1-9][0-9]*\z/', $base) !== 1
            || ($version !== $base && !QueuePublication::newer($version, $base)))
        ) {
            return false;
        }
        unset($expected['version']);
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $actual) || $actual[$key] !== $value) {
                return false;
            }
        }

        return $expected !== [];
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
