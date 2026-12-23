<?php
declare(strict_types=1);

use App\Service\Content\Queue\ApprovedProduction;
use App\Service\Drive\DriveFiles;
use App\Service\Drive\DriveHttp;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\DriveTokens;
use GuzzleHttp\Psr7\Request;

/** Read-only AUT preservation during a held staging deployment window. No issuance or registration. */
final class StagingAutPreservation
{
    private const RESULT_NAME = '~\Aaut018-[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}-result\.zip\z~';
    private string $private;
    private string $output;
    private ?DriveSettings $settings = null;
    private ?DriveHttp $http = null;
    private ?DriveTokens $tokens = null;
    private $lock;
    public string $phase = 'local_originals';
    private Closure $admit;
    private ?Closure $send = null;

    public function __construct(private string $root, ?Closure $send = null)
    {
        $this->private = dirname($root) . '/.staging.workbooks-private';
        $this->output = $this->private . '/deploy-aut';
        $this->admit = $this->admitted(...);
        $this->send = $send;
        require_once __DIR__ . '/deploy-lock.php';
        $this->lock = workbooksDeployLock($this->private . '/deploy.lock');
    }

    private static function need(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException();
        }
    }

    private static function put(string $path, string $bytes): void
    {
        $file = fopen($path, 'xb');
        try {
            self::need(fwrite($file, $bytes) === strlen($bytes) && fflush($file) && fsync($file));
        } finally {
            fclose($file);
        }
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function sources(): array
    {
        $pending = $this->private . '/aut-production-config.pending.json';
        self::need(!file_exists($pending) && !is_link($pending));
        $paths = [];
        // Fixed state and evidence roles only. Credentials, scripts and backup trees stay in their separate stores.
        foreach (['aut-queue-state.json', 'aut-batch-state.json', 'aut-queue-profile.json', 'aut-production-approvals.json',
            'aut-production-' . str_repeat('[0-9a-f]', 64) . '.json',
            'aut-official-original-' . str_repeat('[0-9a-f]', 64),
            'verification.json', 'verification-*.json', 'sakura-shared-mysql.json', 'success.json',
            'drive-work/queue-publication.json', 'drive-work/batch-publication.json', 'drive-work/support-publication.json',
            'drive-work/approved-input-publication.json',
            'drive-work/approved-input-' . str_repeat('[0-9a-f]', 64) . '.zip',
            'drive-work/registration-results.json', 'drive-work/support.zip',
            'drive-work/support-' . str_repeat('[0-9a-f]', 32) . '.zip',
            'drive-work/in-queue-plan-support.zip',
            'drive-work/support-receipt-*.json', 'drive-work/support-issuance-*.json',
            'drive-work/support-observation-*.json', 'drive-work/registration-observation-*.json',
            'drive-work/batch-queue-*.json', 'drive-work/in-batch-*.zip',
            'drive-work/in-*-evidence.zip', 'drive-work/in-*-completion.zip',
            'drive-work/aut017-' . str_repeat('[0-9a-f]', 64) . '.zip',
            'drive-work/aut017-' . str_repeat('[0-9a-f]', 64) . '.json',
            'drive-work/in-aut017-' . str_repeat('[0-9a-f]', 64) . '.zip',
            'drive-work/production-aut017-' . str_repeat('[0-9a-f]', 64) . '.json',
            'drive-work/aut017-commit-*.json',
            'logs/*.log', 'logs/*.log.*'] as $pattern) {
            $base = str_starts_with($pattern, 'logs/') ? $this->root : $this->private;
            foreach (glob($base . '/' . $pattern) as $path) {
                $paths[$path] = true;
            }
        }
        $journal = $this->private . '/aut-batch-state.json';
        if (isset($paths[$journal])) {
            $this->sourceFile($journal);
            $bytes = file_get_contents($journal, length: 8388609);
            self::need(is_string($bytes) && strlen($bytes) <= 8388608);
            $state = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            self::need(is_array($state) && is_array($state['entries'] ?? null));
            foreach ($state['entries'] as $entry) {
                // The old checkout is still live during capture. Only a v3 journal requires the v3 verifier.
                if (($entry['request']['format'] ?? null) === 'aut-production-request-3') {
                    ApprovedProduction::restore($this->private, $this->private . '/drive-work', $entry);
                    if (isset($entry['attempt_id'])) {
                        foreach (['completion', 'evidence'] as $role) {
                            if (isset($entry[$role])) {
                                $sha = $entry[$role]['sha256Checksum'] ?? '';
                                self::need(is_string($sha) && preg_match('/\A[0-9a-f]{64}\z/', $sha) === 1);
                                $path = $this->private . '/drive-work/in-batch-' . $sha . '.zip';
                                $this->sourceFile($path);
                                self::need(filesize($path) === $entry[$role]['size'] && hash_file('sha256', $path) === $sha);
                            }
                        }
                    }
                }
            }
        }
        $official = $this->private . '/aut-official';
        $indexes = [];
        foreach (glob($official . '/*/*/index.json') as $path) {
            $exam = dirname($path);
            self::need(preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', basename(dirname($exam))) === 1
                && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', basename($exam)) === 1);
            $indexes[] = $path;
        }
        if (file_exists($official . '/index.json')) {
            $indexes[] = $official . '/index.json';
        }
        foreach ($indexes as $indexPath) {
            $this->sourceFile($indexPath);
            $paths[$indexPath] = true;
            $index = json_decode(file_get_contents($indexPath), true, flags: JSON_THROW_ON_ERROR);
            if (($index['format'] ?? '') === 'aut-official-example-index-1') {
                foreach ($index['sources'] as $source) {
                    self::need(preg_match('/\A[0-9a-f]{64}\z/', $source['sha256'] ?? '') === 1
                        && ($source['original'] ?? '') === 'sha-' . $source['sha256']);
                    $path = dirname($indexPath) . '/' . $source['original'];
                    $this->sourceFile($path);
                    self::need(hash_file('sha256', $path) === $source['sha256']);
                    $paths[$path] = true;
                }
            }
        }
        $result = [];
        foreach (array_keys($paths) as $path) {
            if (is_dir($path) && !is_link($path)) {
                $this->sourceFile($path, true);
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    self::need(!$file->isLink() && $file->isFile());
                    $result[$file->getPathname()] = hash_file('sha256', $file->getPathname());
                }
            } else {
                $result[$path] = hash_file('sha256', $path);
            }
        }
        ksort($result);
        foreach ($result as $path => $digest) {
            $this->sourceFile($path);
            self::need(is_string($digest));
        }
        return $result;
    }

    // Source files need not have the stricter generated-file mode 0600. Never chmod originals.
    private function sourceFile(string $path, bool $directory = false): void
    {
        $stat = lstat($path);
        $owner = stat($this->private)['uid'];
        self::need(realpath($path) === $path && $stat['uid'] === $owner
            && ($stat['mode'] & 0022) === 0
            && ($stat['mode'] & 0170000) === ($directory ? 0040000 : 0100000)
            && ($directory || $stat['nlink'] === 1));
    }

    private function captureLocal(array $sources): array
    {
        $local = [];
        foreach ($sources as $path => $digest) {
            $name = 'blob-' . $digest;
            if (!file_exists($this->output . '/' . $name)) {
                self::need(copy($path, $this->output . '/' . $name));
            }
            self::need(hash_file('sha256', $this->output . '/' . $name) === $digest);
            $local[$name] = ['path' => $path, 'sha256' => $digest];
        }
        return $local;
    }

    private function admitted(): void
    {
        WorkbooksPrivateJson::open($this->private . '/write-window');
        WorkbooksPrivateJson::open($this->private . '/aut-queue.stop');
        self::need(getcwd() === WORKBOOKS_STAGING_ROOT && getenv('APP_ENV') === 'staging'
            && !file_exists($this->private . '/deployment.json'));
    }

    private function request(string $url, array $query = [], int $limit = 8388608): string
    {
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        // Only OAuth token exchange and GET are used. The existing transport validates all endpoints.
        $response = $this->http->request(new Request('GET', $url, [
            'Authorization' => $this->tokens->authorization(false),
        ]), $limit);
        return (string)$response->getBody();
    }

    private function metadata(string $id): array
    {
        self::need(DriveSettings::validId($id));
        $meta = json_decode($this->request(DriveHttp::API . '/' . $id, [
            'fields' => 'id,name,mimeType,parents,trashed,version,size,sha256Checksum,owners,lastModifyingUser',
        ]), true, flags: JSON_THROW_ON_ERROR);
        self::need(($meta['id'] ?? null) === $id && ($meta['trashed'] ?? true) === false
            && is_string($meta['version'] ?? null) && ctype_digit($meta['version']));
        return $meta;
    }

    private function listing(string $parent, ?array $submissions): array
    {
        self::need(DriveSettings::validId($parent));
        $fields = $submissions === null ? 'id' : 'id,name';
        $query = ['q' => "'$parent' in parents and trashed = false",
            'fields' => "nextPageToken,incompleteSearch,files($fields)", 'pageSize' => 100];
        $files = [];
        $seen = [];
        for ($page = 0; $page < $this->settings->maxPages(); $page++) {
            $data = json_decode($this->request(DriveHttp::API, $query), true, flags: JSON_THROW_ON_ERROR);
            self::need(($data['incompleteSearch'] ?? false) === false && is_array($data['files'] ?? null));
            foreach ($data['files'] as $file) {
                self::need(DriveSettings::validId($file['id'] ?? '') && !isset($files[$file['id']]));
                // The fenced DB snapshot identifies the AUT-018 results that belong to the deployment.
                $files[$file['id']] = $submissions === null || isset($submissions[$file['id']])
                    || preg_match(self::RESULT_NAME, $file['name'] ?? '') !== 1;
            }
            if (!isset($data['nextPageToken'])) {
                ksort($files);
                return array_keys(array_filter($files));
            }
            $token = $data['nextPageToken'];
            self::need(is_string($token) && $token !== '' && !isset($seen[$token]));
            $seen[$token] = true;
            $query['pageToken'] = $token;
        }
        throw new RuntimeException();
    }

    private function remote(bool $capture, ?array $submissions = null): array
    {
        if (!file_exists($this->private . '/drive.json')) {
            // AUT state without its transport configuration cannot be preserved faithfully.
            self::need(!glob($this->private . '/aut-*.json'));
            return [];
        }
        $this->phase = 'drive_configuration';
        $this->settings = DriveSettings::load($this->private, 'staging', dirname($this->root) . '/.workbooks-private');
        $legacy = $this->settings->id('queue_file_id') !== '';
        if ($legacy) {
            $this->settings->requireQueue();
            $this->phase = 'external_results_sheet_unavailable';
            self::need($this->settings->id('results_sheet_id') !== ''
                && DriveSettings::validId($this->settings->id('legacy_results_sheet_id')));
        }
        $this->phase = 'drive_readback';
        $work = $this->output . '/http';
        if (!is_dir($work)) {
            self::need(mkdir($work, 0700));
        }
        $this->http = new DriveHttp($this->settings, new DriveFiles($work), $this->admit, $this->send);
        $this->tokens = new DriveTokens($this->settings->credentials($this->private), $this->http);
        $ids = [];
        $keys = ['support_file_id', 'results_file_id', 'aut017_queue_file_id', 'aut017_requests_file_id'];
        if ($legacy) {
            array_push($keys, 'queue_file_id', 'queue_sheet_id', 'results_sheet_id', 'legacy_results_sheet_id');
        }
        foreach ($keys as $key) {
            if ($this->settings->id($key) === '') {
                continue;
            }
            $ids[$this->settings->id($key)] = $this->settings->id(match ($key) {
                'queue_file_id', 'queue_sheet_id', 'results_sheet_id', 'legacy_results_sheet_id' => 'request_folder_id',
                'support_file_id', 'aut017_queue_file_id', 'aut017_requests_file_id' => 'support_folder_id',
                default => 'results_folder_id',
            });
        }
        if ($this->settings->id('approved_input_file_id') !== '') {
            $ids[$this->settings->id('approved_input_file_id')] = $this->settings->id('request_folder_id');
        }
        $folders = [];
        foreach (['pending_folder_id', 'processed_folder_id', 'evidence_folder_id'] as $key) {
            $parent = $this->settings->id($key);
            if ($parent === '') {
                continue;
            }
            $folder = $this->metadata($parent);
            self::need($folder['mimeType'] === 'application/vnd.google-apps.folder'
                && $folder['parents'] === [$this->settings->id('exchange_folder_id')]);
            $folders[$parent] = $this->listing($parent, $submissions);
            foreach ($folders[$parent] as $id) {
                $ids[$id] = $parent;
            }
        }
        $result = ['folders' => $folders, 'files' => []];
        ksort($ids);
        foreach (array_keys($ids) as $id) {
            $meta = $this->metadata($id);
            self::need(($meta['parents'] ?? []) === [$ids[$id]]);
            $sheets = [];
            foreach (['queue_sheet_id' => 'queueSheetUrl', 'legacy_results_sheet_id' => 'legacyResultsSheetUrl',
                'results_sheet_id' => 'resultsSheetUrl'] as $role => $method) {
                if ($id === $this->settings->id($role)) {
                    self::need($meta['mimeType'] === 'application/vnd.google-apps.spreadsheet');
                    $sheets[$role] = json_decode($this->request($this->settings->$method()), true, flags: JSON_THROW_ON_ERROR);
                    if ($role === 'queue_sheet_id') {
                        $sheets['production_profiles'] = json_decode($this->request($this->settings->profilesSheetUrl()), true, flags: JSON_THROW_ON_ERROR);
                    }
                }
            }
            if ($sheets) {
                $bytes = self::encode($sheets);
            } else {
                self::need(!str_starts_with($meta['mimeType'], 'application/vnd.google-apps.'));
                if ((str_starts_with($meta['name'] ?? '', 'aut017-') || isset($submissions[$id]))
                    && ctype_digit($meta['size'] ?? '') && (float)$meta['size'] > $this->settings->maxBytes()
                ) {
                    $result['files'][$id] = ['metadata' => $meta, 'state' => 'UNCONFIRMED', 'reason' => 'capacity'];
                    continue;
                }
                $response = $this->http->request(new Request('GET', DriveHttp::API . '/' . $id . '?alt=media', [
                    'Authorization' => $this->tokens->authorization(false),
                ]), $this->settings->maxBytes());
                $stream = $response->getBody()->detach();
                self::need(is_resource($stream));
                $payload = 'blob-' . $meta['sha256Checksum'];
                $destination = $capture && !file_exists($this->output . '/' . $payload)
                    ? fopen($this->output . '/' . $payload, 'x+b') : tmpfile();
                try {
                    $size = stream_copy_to_stream($stream, $destination);
                    self::need(fflush($destination) && fsync($destination) && rewind($destination));
                    $hash = hash_init('sha256');
                    self::need(hash_update_stream($hash, $destination) === $size);
                    $digest = hash_final($hash);
                    self::need((string)$size === ($meta['size'] ?? null) && $digest === ($meta['sha256Checksum'] ?? null));
                } finally {
                    fclose($destination);
                    fclose($stream);
                }
                self::need($this->metadata($id) === $meta);
                $result['files'][$id] = ['metadata' => $meta, 'sha256' => $digest, 'size' => $size, 'payload' => $payload];
                continue;
            }
            self::need($this->metadata($id) === $meta);
            $payload = 'blob-' . hash('sha256', $bytes);
            $result['files'][$id] = ['metadata' => $meta, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'payload' => $payload];
            if ($capture && !file_exists($this->output . '/' . $payload)) {
                self::put($this->output . '/' . $payload, $bytes);
            }
        }
        // Detect additions, removals and moves during the capture, not only changes to known files.
        foreach ($folders as $parent => $files) {
            self::need($this->listing($parent, $submissions) === $files);
        }

        return $result;
    }

    public function run(bool $capture, bool $deployed = false, ?array $submissions = null): void
    {
        $this->admitted();
        if ($capture) {
            self::need(!file_exists($this->output) && !is_link($this->output) && mkdir($this->output, 0700));
            $sources = $this->sources();
            $local = $this->captureLocal($sources);
            $environment = json_decode(file_get_contents($this->private . '/environment.json'), true, flags: JSON_THROW_ON_ERROR);
            $rules = array_intersect_key($environment, array_flip(['AUT_QUALITY_APPROVED_RULE', 'AUT_QUALITY_APPROVED_RULE_V2']));
            self::put($this->output . '/quality-rules.json', self::encode($rules));
            $remote = $this->remote(true, $submissions);
            self::need($this->sources() === $sources);
            self::put($this->output . '/inventory.json', self::encode(['rules' => $rules, 'sources' => $sources, 'local' => $local, 'remote' => $remote]));
        } else {
            $this->phase = 'original_generation_changed';
            $record = json_decode(file_get_contents($this->output . '/inventory.json'), true, flags: JSON_THROW_ON_ERROR);
            $environment = json_decode(file_get_contents($this->private . '/environment.json'), true, flags: JSON_THROW_ON_ERROR);
            self::need(file_get_contents($this->output . '/quality-rules.json') === self::encode($record['rules']));
            self::need($record['rules'] === array_intersect_key($environment, array_flip(['AUT_QUALITY_APPROVED_RULE', 'AUT_QUALITY_APPROVED_RULE_V2'])));
            $current = $this->sources();
            $saved = $record['sources'];
            if ($deployed) {
                // The deploy engine advances success.json and smoke can write application logs.
                // Verify their archived bytes below. The new receipt is checked by deploy status.
                $original = fn (string $path): bool => $path !== $this->private . '/success.json'
                    && !str_starts_with($path, $this->root . '/logs/');
                $saved = array_filter($saved, $original, ARRAY_FILTER_USE_KEY);
                $current = array_filter($current, $original, ARRAY_FILTER_USE_KEY);
            }
            self::need($saved === $current && $record['remote'] === $this->remote(false, $submissions));
            foreach ($record['remote']['files'] ?? [] as $file) {
                if (($file['state'] ?? '') === 'UNCONFIRMED') {
                    continue;
                }
                self::need(hash_file('sha256', $this->output . '/' . $file['payload']) === $file['sha256']);
            }
            foreach ($record['local'] as $name => $file) {
                self::need(hash_file('sha256', $this->output . '/' . $name) === $file['sha256']);
            }
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
set_error_handler(static function (): never { throw new RuntimeException(); });
ob_start(static fn () => '');
try {
    $root = getcwd();
    if ($root !== '/home/heibon-salaryman/staging.workbooks' || getenv('WORKBOOKS_DEPLOY_LOCK_FD') !== '3'
        || !in_array($argv[1] ?? '', ['capture', 'verify', 'verify-deployed'], true)) {
        throw new RuntimeException();
    }
    require_once $root . '/vendor/autoload.php';
    require_once __DIR__ . '/DriveSettings.php';
    require_once __DIR__ . '/DriveHttp.php';
    require_once $root . '/config/environment.php';
    $preservation = new StagingAutPreservation($root);
    $input = stream_get_contents(STDIN);
    $submissions = json_decode($input === '' ? 'null' : $input, true, flags: JSON_THROW_ON_ERROR);
    $preservation->run($argv[1] === 'capture', deployed: $argv[1] === 'verify-deployed', submissions: $submissions);
    ob_end_clean();
    echo "OK AUT originals preserved and generation matched\n";
} catch (Throwable) {
    ob_end_clean();
    echo json_encode(['phase' => isset($preservation) ? $preservation->phase : 'staging_lock_environment']) . "\n";
    fwrite(STDERR, "FAIL AUT preservation: local originals, Drive/Sheets access, generation or capacity; keep stopped\n");
    exit(1);
}
