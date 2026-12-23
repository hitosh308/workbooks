<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Drive;

use App\Service\Content\Queue\BatchQueue;
use App\Service\Content\Queue\ProductionSnapshot;
use App\Service\Drive\DriveClient;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\DriveFiles;
use App\Service\Drive\DriveHttp;
use App\Service\Drive\DriveRun;
use App\Service\Drive\DriveSettings;
use App\Service\Drive\DriveTokens;
use App\Service\Drive\QueueCommands;
use App\Service\Drive\QueuePublication;
use App\Service\Drive\SupportArchive;
use App\Service\Drive\SupportReceipts;
use App\Service\Drive\SupportRefresh;
use Cake\Database\Connection;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use StagingAutPreservation;
use ZipArchive;

class DriveClientTest extends TestCase
{
    private const EMAIL = 'fixture@testing.invalid.iam.gserviceaccount.com';
    private const PENDING = "fixture\x00zip";
    private const UPDATE = '{"updated":true}';

    protected string $private;
    protected string $work;
    private string $publicKey;
    protected string $results = '{}';
    private int $version = 1;
    protected bool $disconnect = false;
    protected bool $commit = true;
    protected int $patches = 0;
    protected ?Closure $override = null;
    protected array $history = [];
    private ?array $properties = ['workbooks_environment' => 'staging'];

    public function testLegacyWriteInterlockKeepsReadOnlyCommandsAvailable(): void
    {
        $this->profile(['enabled' => '0', 'aut017_enabled' => '1']);
        $profile = file_get_contents($this->private . '/drive.json');
        $blocked = ['update', 'refresh-support', 'register-package', 'resend-results', 'queue-initialize',
            'queue-tick', 'queue-register', 'queue-hold', 'queue-resume', 'queue-recover-aut-req-011',
            'production-config-apply', 'production-config-rollback', 'production-config-queue'];
        foreach ($blocked as $command) {
            $this->failure('legacy_route_disabled', fn() => DriveSettings::requireLegacyWrite(
                $this->private,
                'staging',
                $command,
            ));
        }
        foreach (
            ['queue-state', 'queue-official', 'production-config-master', 'production-config-dry-run',
            'list', 'metadata', 'download', 'verify'] as $command
        ) {
            DriveSettings::requireLegacyWrite($this->private, 'staging', $command);
        }
        self::assertSame($profile, file_get_contents($this->private . '/drive.json'));
        self::assertSame([], $this->history);
        $this->profile(['enabled' => '0', 'aut017_enabled' => '0']);
        DriveSettings::requireLegacyWrite($this->private, 'staging', 'production-config-rollback');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->private = sys_get_temp_dir() . '/aut002-' . bin2hex(random_bytes(16));
        $this->work = $this->private . '/drive-work';
        self::assertTrue(mkdir($this->work, 0700, true));
        $this->write($this->private . '/deploy.lock', '');
        $this->write($this->work . '/support.zip', self::PENDING);
        $this->write($this->work . '/results.json', self::UPDATE);
        $this->profile();

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        $this->publicKey = openssl_pkey_get_details($key)['key'];
        $this->write($this->private . '/drive-service-account.json', json_encode([
            'type' => 'service_account',
            'client_email' => self::EMAIL,
            'private_key_id' => str_repeat('a', 40),
            'private_key' => $pem,
            'token_uri' => DriveSettings::TOKEN_URI,
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->private, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->private);
        parent::tearDown();
    }

    public function testSignedReadonlyTokenAndPagination(): void
    {
        $client = $this->client();
        $list = $client->listPending();
        self::assertSame(['package1', 'package2'], array_column($list, 'id'));
        self::assertSame($list[0], $client->metadata('package1'));
        self::assertSame([DriveTokens::READ], $this->scopes());
        self::assertSame(0, $this->patches);
    }

    public function testDbProductionFixedFilesAreManagedAndEnvironmentBound(): void
    {
        $profile = [
            'aut017_enabled' => '1', 'aut017_requests_file_id' => 'aut017-requests-file',
            'aut017_queue_file_id' => 'aut017-queue-file',
        ];
        $this->profile(['aut017_requests_file_id' => 'support'] + $profile);
        $this->failure('configuration', fn() => DriveSettings::load($this->private, 'staging'));
        $this->profile($profile);

        $wrongEnvironment = 'production';
        $version = '1';
        $this->override = function (RequestInterface $request) use (&$wrongEnvironment, &$version): ?array {
            if (basename($request->getUri()->getPath()) !== 'aut017-queue-file') {
                return null;
            }
            self::assertSame('GET', $request->getMethod());
            if (str_contains($request->getUri()->getQuery(), 'alt=media')) {
                return [200, '{}'];
            }

            return [200, [
                'id' => 'aut017-queue-file', 'trashed' => false, 'parents' => ['support-folder'],
                'name' => 'aut017-queue.json', 'mimeType' => DriveSettings::JSON, 'version' => $version,
                'size' => '2', 'sha256Checksum' => hash('sha256', '{}'),
                'properties' => $wrongEnvironment === '' ? [] : ['workbooks_environment' => $wrongEnvironment],
            ]];
        };
        $client = $this->client();
        $this->failure('queue_managed', fn() => $client->update('aut017-queue'));
        foreach (['production', ''] as $wrongEnvironment) {
            $this->failure('environment', fn() => $client->inspectFixed('aut017-queue', static function (): void {
            }));
        }
        $wrongEnvironment = 'staging';
        $file = $client->inspectFixed('aut017-queue', static function (StreamInterface $body): void {
            self::assertSame('{}', (string)$body);
        });
        self::assertSame('1', $file['version']);
        $this->write($this->work . '/aut017-queue.json', '{"next":true}');
        $moveVersion = static function () use (&$version): void {
            $version = '2';
        };
        $this->failure('changed', fn() => $client->update(
            'aut017-queue',
            expectedBase: $file,
            beforeWrite: $moveVersion,
        ));
        $later = $client->inspectFixed('aut017-queue', static function (): void {
        }, $file);
        self::assertSame('2', $later['version']);
        self::assertSame(0, $this->patches);

        $other = $this->private . '/other';
        self::assertTrue(mkdir($other, 0700));
        $production = [
            'environment' => 'production', 'enabled' => '1',
            'service_account_email' => 'other@testing.invalid.iam.gserviceaccount.com',
            'exchange_folder_id' => 'prod-exchange', 'support_folder_id' => 'prod-support-folder',
            'pending_folder_id' => 'prod-pending', 'results_folder_id' => 'prod-results-folder',
            'support_file_id' => 'prod-support', 'results_file_id' => 'prod-results',
        ];
        $this->write($other . '/drive.json', json_encode($production + $profile, JSON_THROW_ON_ERROR));
        $this->failure('environment', fn() => DriveSettings::load($this->private, 'staging', $other));
        $this->write($other . '/drive.json', json_encode($production + [
            'aut017_queue_file_id' => 'production-aut017-queue', 'aut017_requests_file_id' => 'production-aut017-requests',
        ] + $profile, JSON_THROW_ON_ERROR));
        self::assertSame('production-aut017-queue', DriveSettings::load($other, 'production', $this->private)
            ->writable('aut017-queue')['id']);
    }

    /** @return iterable<string,array{array<string,string>|null}> */
    public static function unlabelledProperties(): iterable
    {
        yield 'properties omitted' => [null];
        yield 'only an unrelated property' => [['source' => 'fixture']];
    }

    #[DataProvider('unlabelledProperties')]
    public function testFilesAndFoldersWithoutEnvironmentProperty(?array $properties): void
    {
        $this->properties = $properties;
        $client = $this->client();
        self::assertSame(['package1', 'package2'], array_column($client->listPending(), 'id'));
        self::assertSame('support', $client->metadata('support')['id']);
        self::assertSame(hash('sha256', self::PENDING), $client->download('package1', 'bundle.zip')['sha256Checksum']);
        self::assertSame(self::PENDING, file_get_contents($this->work . '/in-bundle.zip'));
        self::assertSame('updated', $client->update('support')['result']);
        self::assertSame('updated', $client->update('results')['result']);
        self::assertSame(2, $this->patches);
    }

    public function testPaginationIsBounded(): void
    {
        $this->profile(['max_pages' => '1']);
        $this->failure('page_limit', fn() => $this->client()->listPending());
    }

    public function testListRejectsFixedIdEvenWithItsCorrectMetadata(): void
    {
        $this->override = function (RequestInterface $request): ?array {
            return $request->getUri()->getPath() === '/drive/v3/files'
                ? [200, ['files' => [$this->record('results')]]]
                : null;
        };
        $this->failure('target', fn() => $this->client()->listPending());
    }

    public function testDownloadAndAtomicPublication(): void
    {
        $this->write($this->work . '/.drive-part-abandoned', 'partial');
        $result = $this->client()->download('package1', 'bundle.zip');
        self::assertSame(hash('sha256', self::PENDING), $result['sha256Checksum']);
        self::assertSame(self::PENDING, file_get_contents($this->work . '/in-bundle.zip'));
        self::assertSame(0600, fileperms($this->work . '/in-bundle.zip') & 0777);
        self::assertSame(['.drive-part-abandoned'], array_map('basename', glob($this->work . '/.drive-part-*')));
    }

    /** @return iterable<string,array{string,string}> */
    public static function downloadFailures(): iterable
    {
        yield 'truncated' => ['partial', 'integrity'];
        yield 'same length corrupt' => [str_repeat('x', strlen(self::PENDING)), 'integrity'];
        yield 'response over limit' => [str_repeat('x', 100), 'capacity'];
    }

    #[DataProvider('downloadFailures')]
    public function testFailedDownloadLeavesLastGoodFile(string $body, string $category): void
    {
        $this->profile(['max_bytes' => '20']);
        $this->write($this->work . '/in-bundle.zip', 'earlier verified');
        $this->override = fn(RequestInterface $request): ?array => $request->getUri()->getQuery() === 'alt=media&supportsAllDrives=true' ? [200, $body] : null;

        $this->failure($category, fn() => $this->client()->download('package1', 'bundle.zip'));
        self::assertSame('earlier verified', file_get_contents($this->work . '/in-bundle.zip'));
        self::assertSame([], glob($this->work . '/.drive-part-*'));
    }

    public function testVersionIncreaseDuringDownloadPreservesVerifiedPublication(): void
    {
        $this->override = function (RequestInterface $request): ?array {
            if ($request->getUri()->getQuery() === 'alt=media&supportsAllDrives=true') {
                $this->version++;
            }

            return null;
        };
        self::assertSame('2', $this->client()->download('package1', 'bundle.zip')['version']);
        self::assertSame(self::PENDING, file_get_contents($this->work . '/in-bundle.zip'));
    }

    public function testSupportIssuanceEightAcceptsByteVerifiedVersionNineWithoutRewritingHistory(): void
    {
        $this->profile(['support_enabled' => '1']);
        unlink($this->work . '/support.zip');
        $this->supportCandidate($this->work . '/support.zip', '9345737898fcccc4f883ebc5ce13a1a5');
        $this->results = file_get_contents($this->work . '/support.zip');
        $manifest = SupportArchive::verify($this->work . '/support.zip', 'staging', 33554432);
        $this->version = 8;
        $file = $this->client()->metadata('support');
        SupportReceipts::confirm($this->work, $manifest);
        SupportReceipts::confirmIssuance($this->work, $manifest, $file, 'support-folder');
        $receipt = SupportReceipts::readIssuance($this->work, $manifest['snapshot_id']);
        $this->version = 9;
        SupportReceipts::confirmIssuance($this->work, $manifest, $this->client()->metadata('support'), 'support-folder');
        $settings = DriveSettings::load($this->private, 'staging');
        $commands = new QueueCommands(
            $this->private,
            $this->work,
            $settings,
            new DriveRun($this->private, 'staging'),
            $this->client(...),
            static fn() => throw new RuntimeException('DB must not be used'),
        );
        $method = new ReflectionMethod($commands, 'support');
        $verifiedAt = (new DateTimeImmutable($manifest['generated_at']))->modify('+1 second');
        [$observedReceipt] = $method->invoke($commands, $this->client(), $verifiedAt);
        self::assertSame($receipt, $observedReceipt);
        self::assertSame($receipt, SupportReceipts::readIssuance($this->work, $manifest['snapshot_id']));
        $audit = json_decode(file_get_contents($this->work . '/support-observation-'
            . $manifest['snapshot_id'] . '-9.json'), true);
        self::assertSame('8', $audit['issuance']['drive_version']);
        self::assertSame('9', $audit['after']['version']);
        $this->failure('queue_artifact_changed', fn() => SupportReceipts::observe(
            $this->work,
            $settings,
            $this->client(),
            $receipt,
            static function (): void {
            },
            '10',
        ));
        self::assertSame(0, $this->patches);
        $this->version = 8;
        $this->failure('queue_artifact_changed', fn() => $method->invoke(
            $commands,
            $this->client(),
            $verifiedAt,
        ));
    }

    public function testVersionDecreaseDuringDownloadIsRejected(): void
    {
        $this->version = 9;
        $this->override = function (RequestInterface $request): ?array {
            if (str_starts_with($request->getUri()->getQuery(), 'alt=media')) {
                $this->version = 8;
            }

            return null;
        };
        $this->failure('changed', fn() => $this->client()->download('package1', 'bundle.zip'));
        self::assertFileDoesNotExist($this->work . '/in-bundle.zip');
    }

    public function testCurrentMetadataMustMatchEveryPinnedContentField(): void
    {
        $record = ['id' => 'support', 'mimeType' => DriveSettings::ZIP, 'size' => 57817,
            'sha256Checksum' => str_repeat('a', 64), 'version' => '8'];
        self::assertTrue(DriveClient::matches($record, ['version' => '9'] + $record));
        foreach (
            ['id' => 'other', 'mimeType' => DriveSettings::JSON, 'size' => 57818,
            'sha256Checksum' => str_repeat('b', 64), 'version' => '7'] as $key => $value
        ) {
            self::assertFalse(DriveClient::matches($record, [$key => $value] + $record));
        }
        self::assertTrue(DriveClient::matches(
            ['version' => '9999999999999999999'] + $record,
            ['version' => '10000000000000000000'] + $record,
        ));
    }

    public function testMaintenanceBegunDuringTransferStopsPublication(): void
    {
        $this->override = function (RequestInterface $request): ?array {
            if ($request->getUri()->getQuery() === 'alt=media&supportsAllDrives=true') {
                $this->write($this->private . '/write-window', '');
            }

            return null;
        };
        $this->failure('maintenance', fn() => $this->client()->download('package1', 'bundle.zip'));
        self::assertFileDoesNotExist($this->work . '/in-bundle.zip');
    }

    public function testFixedUpdateAndRepeatWithUnchangedBytes(): void
    {
        $client = $this->client();
        self::assertSame('updated', $client->update('results')['result']);
        self::assertSame(self::UPDATE, $this->results);
        self::assertSame('verified', $client->update('results', verifyOnly: true)['result']);
        self::assertSame('current', $client->update('results')['result']);
        self::assertSame([DriveTokens::READ, DriveTokens::WRITE], $this->scopes());
        self::assertSame(1, $this->patches);
        $this->failure('target', fn() => $client->update('package1'));
        self::assertSame(1, $this->patches);
    }

    public function testSupportIsTheOtherFixedWriteTarget(): void
    {
        // Keep the result within the mock's single backing store while verifying the full PATCH contract.
        self::assertSame('updated', $this->client()->update('support')['result']);
        self::assertSame(self::PENDING, $this->results);
        self::assertSame(1, $this->patches);
    }

    public function testAmbiguousUpdateIsReconciledWithoutResend(): void
    {
        $this->disconnect = true;
        self::assertSame('reconciled', $this->client()->update('results')['result']);
        self::assertSame(self::UPDATE, $this->results);
        self::assertSame(1, $this->patches);
    }

    public function testInterruptedUpdateWithUnchangedBaseWaitsForNextInvocation(): void
    {
        $this->disconnect = true;
        $this->commit = false;
        $failure = $this->failure('transport', fn() => $this->client()->update('results'));
        self::assertTrue($failure->retryable);
        self::assertTrue($failure->updateUnconfirmed);
        self::assertSame(1, $this->patches);
    }

    /** @return iterable<string,array{array<mixed>,string}> */
    public static function wrongTargets(): iterable
    {
        yield 'id' => [['id' => 'unrelated'], 'target'];
        yield 'parent' => [['parents' => ['other']], 'target'];
        yield 'type' => [['mimeType' => 'text/plain'], 'target'];
        yield 'name' => [['name' => 'another.json'], 'target'];
        yield 'trashed' => [['trashed' => true], 'target'];
        yield 'environment' => [['properties' => ['workbooks_environment' => 'production']], 'environment'];
        yield 'environment present but null' => [['properties' => ['workbooks_environment' => null]], 'environment'];
        yield 'oversize metadata' => [['size' => '999999999999'], 'capacity'];
    }

    #[DataProvider('wrongTargets')]
    public function testRejectsMismatchedTarget(array $replace, string $category): void
    {
        $this->override = fn(RequestInterface $request): ?array => $request->getUri()->getPath() === '/drive/v3/files/results'
            ? [200, $replace + $this->record('results')]
            : null;

        $this->failure($category, fn() => $this->client()->update('results'));
        self::assertSame([DriveTokens::READ], $this->scopes());
        self::assertSame(0, $this->patches);
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function misplacedDriveItems(): iterable
    {
        yield 'support at exchange root' => ['support', 'support', 'exchange'];
        yield 'results under support folder' => ['results', 'results', 'support-folder'];
        yield 'support folder under another root' => ['support', 'support-folder', 'other-exchange'];
        yield 'results folder under another root' => ['results', 'results-folder', 'other-exchange'];
    }

    #[DataProvider('misplacedDriveItems')]
    public function testFixedUpdatesRequireTheConfiguredFolderChain(string $role, string $id, string $wrongParent): void
    {
        $this->properties = null;
        $this->override = fn(RequestInterface $request): ?array => $request->getUri()->getPath() === '/drive/v3/files/' . $id
            ? [200, ['parents' => [$wrongParent]] + $this->record($id)]
            : null;

        $this->failure('target', fn() => $this->client()->update($role));
        self::assertSame([DriveTokens::READ], $this->scopes());
        self::assertSame(0, $this->patches);
    }

    public function testPendingDownloadRejectsAnUnlabelledFileOutsideTheQueue(): void
    {
        $this->properties = null;
        $this->override = fn(RequestInterface $request): ?array => $request->getUri()->getPath() === '/drive/v3/files/unrelated'
            ? [200, ['parents' => ['other-pending']] + $this->record('unrelated')]
            : null;

        $this->failure('target', fn() => $this->client()->download('unrelated', 'bundle.zip'));
        self::assertFileDoesNotExist($this->work . '/in-bundle.zip');
    }

    public function testChildFolderWithOtherEnvironmentStopsAccess(): void
    {
        $this->override = fn(RequestInterface $request): ?array => $request->getUri()->getPath() === '/drive/v3/files/pending'
            ? [200, ['properties' => ['workbooks_environment' => 'production']] + $this->record('pending')]
            : null;

        $this->failure('environment', fn() => $this->client()->listPending());
        self::assertNotContains('GET /drive/v3/files', $this->history);
    }

    public function testConfiguredFoldersAreNotFileTargets(): void
    {
        $client = $this->client();
        foreach (['exchange', 'pending', 'support-folder', 'results-folder'] as $id) {
            $this->failure('target', fn() => $client->metadata($id));
        }
        self::assertSame([], $this->history);
    }

    public function testReadRetriesTransportFailureAndHonorsAttemptLimit(): void
    {
        $calls = 0;
        $this->override = static function (RequestInterface $request) use (&$calls): ?array {
            if ($request->getUri()->getPath() === '/drive/v3/files/exchange') {
                $calls++;
                if ($calls === 1) {
                    throw new RuntimeException('sensitive response or request');
                }
            }

            return null;
        };
        self::assertSame('results', $this->client()->metadata('results')['id']);
        self::assertSame(2, $calls);

        $this->profile(['max_attempts' => '1']);
        $calls = 0;
        $failure = $this->failure('transport', fn() => $this->client()->metadata('results'));
        self::assertNull($failure->getPrevious());
        self::assertSame(1, $calls);
    }

    public function testOnlyRecognizedGoogle403RateLimitsAreRetryable(): void
    {
        $this->profile(['max_attempts' => '1']);
        $reasons = ['rateLimitExceeded'];
        $this->override = static function (RequestInterface $request) use (&$reasons): ?array {
            if ($request->getUri()->getPath() !== '/drive/v3/files/exchange') {
                return null;
            }

            return [403, ['error' => ['errors' => array_map(static fn(string $reason) => [
                'reason' => $reason, 'message' => 'private response',
            ], $reasons)]]];
        };
        $read = fn() => $this->client()->metadata('results');
        self::assertTrue($this->failure('rate_limit', $read)->retryable);
        $reasons = ['userRateLimitExceeded'];
        self::assertTrue($this->failure('rate_limit', $read)->retryable);
        $reasons[] = 'insufficientPermissions';
        self::assertFalse($this->failure('permission', $read)->retryable);
    }

    /** @return iterable<string,array{int,string}> */
    public static function rejectedResponses(): iterable
    {
        yield 'credentials' => [400, 'authentication'];
        yield 'unauthorized' => [401, 'authentication'];
        yield 'permission' => [403, 'permission'];
        yield 'redirect' => [302, 'redirect'];
    }

    #[DataProvider('rejectedResponses')]
    public function testOAuthRejectionDoesNotLeakOrRetry(int $status, string $category): void
    {
        $calls = 0;
        $this->override = static function () use ($status, &$calls): array {
            $calls++;

            return [$status, 'private raw response'];
        };
        $failure = $this->failure($category, fn() => $this->client()->metadata('results'));
        self::assertSame($category, $failure->getMessage());
        self::assertNull($failure->getPrevious());
        self::assertSame(1, $calls);
    }

    public function testUnexpectedEndpointIsRejectedBeforeTransport(): void
    {
        $settings = DriveSettings::load($this->private, 'staging');
        $http = new DriveHttp($settings, new DriveFiles($this->work), static function (): void {
        }, $this->send(...));
        $request = new Request('GET', 'https://wwwXgoogleapis.com/drive/v3/files');
        $this->failure('endpoint', fn() => $http->request($request, 1000));
        $unapproved = new Request('PATCH', DriveHttp::uploadUrl('package1'));
        $this->failure('endpoint', fn() => $http->request($unapproved, 1000));
        self::assertSame([], $this->history);
    }

    public function testDisabledMismatchedAndInsecurePrivateSettings(): void
    {
        $path = $this->private . '/drive.json';
        unlink($path);
        $this->failure('disabled', fn() => DriveSettings::load($this->private, 'staging'));
        $this->profile(['enabled' => '0']);
        $this->failure('disabled', fn() => DriveSettings::load($this->private, 'staging'));
        $this->profile(['environment' => 'production']);
        $this->failure('environment', fn() => DriveSettings::load($this->private, 'staging'));
        $this->profile();
        chmod($path, 0644);
        $this->failure('private_configuration', fn() => DriveSettings::load($this->private, 'staging'));

        $this->profile();
        $key = $this->private . '/drive-service-account.json';
        chmod($key, 0644);
        $settings = DriveSettings::load($this->private, 'staging');
        $this->failure('private_configuration', fn() => $settings->credentials($this->private));
        chmod($key, 0600);
        rename($key, $key . '.copy');
        symlink($key . '.copy', $key);
        $this->failure('private_configuration', fn() => $settings->credentials($this->private));
    }

    public function testCounterpartCannotReuseIdsOrServiceAccount(): void
    {
        $other = $this->private . '/other';
        mkdir($other, 0700);
        $file = $other . '/drive.json';
        $overlaps = [
            'pending_folder_id' => 'support',
            'support_folder_id' => 'pending',
            'results_folder_id' => 'support-folder',
            'exchange_folder_id' => 'results-folder',
        ];
        foreach ($overlaps as $field => $id) {
            $this->write($file, json_encode(['environment' => 'production', $field => $id], JSON_THROW_ON_ERROR));
            $this->failure('environment', fn() => DriveSettings::load($this->private, 'staging', $other));
        }
        $this->write($file, json_encode(['environment' => 'production', 'service_account_email' => self::EMAIL]));
        $this->failure('environment', fn() => DriveSettings::load($this->private, 'staging', $other));
        $this->write($file, '{"environment":"production","pending_folder_id":"other-pending"}');
        self::assertSame('staging', DriveSettings::load($this->private, 'staging', $other)->environment);
    }

    public function testBothNewFolderIdsAreRequiredAndDistinct(): void
    {
        $invalid = [
            ['support_folder_id' => ''],
            ['results_folder_id' => ''],
            ['support_folder_id' => 'pending'],
            ['results_folder_id' => 'support-folder'],
            ['results_folder_id' => 'results'],
        ];
        foreach ($invalid as $override) {
            $this->profile($override);
            $this->failure('configuration', fn() => DriveSettings::load($this->private, 'staging'));
        }
    }

    public function testDeploymentLockAndMaintenanceMarkers(): void
    {
        $run = new DriveRun($this->private, 'staging');
        self::assertSame('done', $run->exclusive(function () use ($run): string {
            $this->failure('busy', fn() => $run->exclusive(static fn() => null));

            return 'done';
        }));
        foreach (['write-window', 'deployment.json'] as $marker) {
            $path = $this->private . '/' . $marker;
            $this->write($path, '');
            $this->failure('maintenance', fn() => $run->exclusive(static fn() => null));
            unlink($path);
        }
        $production = new DriveRun($this->private, 'production');
        $this->failure('maintenance', fn() => $production->exclusive(static fn() => null));
    }

    public function testSupportRefreshIsDisabledByDefaultAndRecoversWithoutAnotherPatch(): void
    {
        $run = new DriveRun($this->private, 'staging');
        $evidence = [];
        $refresh = function () use ($run, &$evidence): array {
            return $run->exclusive(function () use ($run, &$evidence): array {
                return SupportRefresh::run(
                    DriveSettings::load($this->private, 'staging'),
                    $run,
                    $this->work,
                    static fn() => self::fail('Recovery must not connect to the database.'),
                    $this->client(...),
                    static function (array $manifest) use (&$evidence): void {
                        $evidence[] = $manifest['snapshot_id'];
                    },
                );
            });
        };
        $this->failure('disabled', $refresh);
        self::assertSame([], $this->history);
        $this->profile(['support_enabled' => '1']);
        $pending = $this->work . '/' . SupportRefresh::PENDING;
        $id = str_repeat('a', 32);
        $this->supportCandidate($pending, $id);
        $candidate = file_get_contents($pending);
        self::assertIsString($candidate);

        // A read-back mismatch retains both the candidate and the prior confirmed archive.
        self::assertTrue($this->failure('integrity', $refresh)->updateUnconfirmed);
        self::assertSame($candidate, file_get_contents($pending));
        self::assertSame(self::PENDING, file_get_contents($this->work . '/support.zip'));
        self::assertSame('{}', $this->results);
        self::assertSame(0, $this->patches);

        // Simulate a prior PATCH that committed before its caller was interrupted.
        $this->results = $candidate;
        $result = $refresh();
        self::assertSame('verified', $result['result']);
        self::assertSame($id, $result['snapshot_id']);
        self::assertSame([$id, $id], $evidence);
        self::assertFileDoesNotExist($pending);
        self::assertSame($candidate, file_get_contents($this->work . '/support.zip'));
        self::assertSame($id, SupportReceipts::read($this->work, $id)['snapshot_id']);
        self::assertSame(0, $this->patches);
    }

    public function testResultsV2UsesTypedCellsAndReconcilesUnknownWrite(): void
    {
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_worker_email' => 'worker@example.invalid', 'queue_owner_email' => 'owner@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
            'results_sheet_id' => 'display', 'results_tab_id' => '42',
        ]);
        $rows = [['values' => array_map(static fn($v) => [
            'userEnteredValue' => ['stringValue' => $v],
        ], BatchQueue::HEADER)]];
        $writes = 0;
        $tab = 42;
        $title = 'ResultsV2';
        $changing = true;
        $version = 4;
        $this->override = static function (RequestInterface $request) use (
            &$rows,
            &$writes,
            &$tab,
            &$title,
            &$changing,
            &$version,
        ): ?array {
            $uri = $request->getUri();
            $id = basename($uri->getPath());
            if ($uri->getHost() === 'sheets.googleapis.com') {
                self::assertSame('Bearer fixture-write', $request->getHeaderLine('Authorization'));
                if ($request->getMethod() === 'POST') {
                    self::assertSame('display:batchUpdate', $id);
                    $payload = json_decode((string)$request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $write = $payload['requests'][0]['updateCells'];
                    self::assertSame(42, $write['start']['sheetId']);
                    $rows = $write['rows'];
                    self::assertSame(['stringValue' => '=literal'], $rows[1]['values'][17]['userEnteredValue']);
                    self::assertSame(['numberValue' => 48], $rows[1]['values'][13]['userEnteredValue']);
                    self::assertSame(['boolValue' => false], $rows[1]['values'][19]['userEnteredValue']);
                    $writes++;

                    return [503, 'lost response'];
                }
                self::assertSame('display', $id);
                self::assertStringContainsString('ResultsV2%21A%3AT', $uri->getQuery());

                if ($changing) {
                    $version++;
                }

                return [200, ['sheets' => [['properties' => ['sheetId' => $tab, 'title' => $title],
                    'data' => [['rowData' => $rows]]]]]];
            }

            return match ($id) {
                'requests' => [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'],
                    'mimeType' => DriveSettings::FOLDER]],
                'display' => [200, ['id' => $id, 'trashed' => false, 'parents' => ['requests'],
                    'mimeType' => 'application/vnd.google-apps.spreadsheet', 'version' => (string)$version,
                    'owners' => [['emailAddress' => 'owner@example.invalid']], 'capabilities' => ['canEdit' => true]]],
                default => null,
            };
        };
        $client = $this->client();
        $next = [BatchQueue::HEADER, array_replace(array_fill(0, 20, ''), [
            0 => 'request-A', 1 => 'DONE', 13 => 48, 17 => '=literal', 18 => false, 19 => false,
        ])];
        $sync = static fn() => $client->syncResults([BatchQueue::HEADER], $next);
        self::assertTrue($this->failure('sheet_version_changed', $sync)->retryable);
        self::assertSame(0, $writes);
        $changing = false;
        self::assertTrue($this->failure('transport', $sync)->updateUnconfirmed);
        $sync();
        $tab = 0;
        self::assertFalse($this->failure('sheet_tab_id', $sync)->retryable);
        $tab = 42;
        $title = 'Unexpected';
        $this->failure('sheet_tab_title', $sync);
        $title = 'ResultsV2';
        $rows[1]['values'][0]['userEnteredValue'] = ['stringValue' => 'another'];
        $this->failure('sheet_conflict', $sync);
        $rows[1]['values'][0]['userEnteredValue'] = ['formulaValue' => '=1'];
        $this->failure('sheet_value', $sync);
        $rows = array_fill(0, 5002, []);
        $this->failure('sheet_row_limit', $sync);
        self::assertSame(1, $writes);
    }

    public function testQueueReadsOnlyTheApprovedSheetAndVersionedPrivateEvidence(): void
    {
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_worker_email' => 'worker@example.invalid', 'queue_owner_email' => 'owner@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
        ]);
        $media = 'archived fixture bytes';
        $run = 'run-' . str_repeat('f', 32);
        $record = ['id' => 'evidence-one', 'mimeType' => DriveSettings::ZIP, 'size' => strlen($media),
            'sha256Checksum' => hash('sha256', $media), 'version' => '7'];
        $wrongParent = false;
        $writer = 'worker@example.invalid';
        $canEdit = false;
        $version = '4';
        $mutateSheet = false;
        $this->override = static function (RequestInterface $request) use (
            &$wrongParent,
            &$writer,
            &$canEdit,
            &$version,
            &$mutateSheet,
            $media,
            $record,
            $run,
        ): ?array {
            $path = $request->getUri()->getPath();
            $id = basename($path);
            $visible = ['id' => $id, 'trashed' => false, 'parents' => ['exchange']];
            if ($request->getUri()->getHost() === 'sheets.googleapis.com') {
                self::assertSame('Bearer fixture-read', $request->getHeaderLine('Authorization'));
                if (str_ends_with($path, '/values:batchGet')) {
                    if ($mutateSheet) {
                        $version = '6';
                    }

                    return [200, ['valueRanges' => [['range' => 'Profiles!A1:G2', 'values' => [['profiles']]],
                        ['range' => 'Allocations!A1:G2', 'values' => [['allocations']]]]]];
                }
                self::assertSame('/v4/spreadsheets/owner-sheet/values/Queue%21A%3AG', $path);
                self::assertSame('valueRenderOption=FORMULA', $request->getUri()->getQuery());
                if ($mutateSheet) {
                    $version = '5';
                }

                return [200, ['values' => [['request_id']]]];
            }

            return match ($id) {
                'requests', 'evidence' => [200, $visible + ['mimeType' => DriveSettings::FOLDER]],
                'owner-sheet' => [200, ['parents' => ['requests']] + $visible + [
                    'mimeType' => 'application/vnd.google-apps.spreadsheet',
                    'owners' => [['emailAddress' => 'owner@example.invalid']],
                    'capabilities' => ['canEdit' => $canEdit], 'version' => $version,
                ]],
                'evidence-one' => str_starts_with($request->getUri()->getQuery(), 'alt=media')
                    ? [200, $media]
                    : [200, ['parents' => [$wrongParent ? 'other-environment' : 'evidence']] + $visible
                        + ['name' => $run . '-evidence.zip', 'size' => (string)strlen($media),
                            'owners' => [['emailAddress' => 'worker@example.invalid']],
                            'lastModifyingUser' => ['emailAddress' => $writer]] + $record],
                default => null,
            };
        };
        $client = $this->client();
        self::assertSame([['request_id']], $client->queueRows());
        self::assertSame(
            ['version' => '4', 'profiles' => [['profiles']], 'allocations' => [['allocations']]],
            $client->productionRows(),
        );
        $input = $client->queueSnapshot();
        self::assertSame(['version' => '4', 'rows' => [['request_id']]], $input);
        self::assertSame('4', $client->productionRows($input['version'])['version']);
        // Each individual read is stable, but a change between reads must reject issuance.
        $version = '5';
        self::assertTrue($this->failure('changed', fn() => $client->productionRows($input['version']))->retryable);
        $version = '4';
        $canEdit = true;
        $this->failure('queue_permission', $client->queueRows(...));
        $canEdit = false;
        $mutateSheet = true;
        self::assertTrue($this->failure('changed', $client->queueRows(...))->retryable);
        self::assertTrue($this->failure('changed', $client->productionRows(...))->retryable);
        $version = '4';
        self::assertTrue($this->failure('changed', fn() => $client->productionRows('4'))->retryable);
        $mutateSheet = false;
        $transport = $this->override;
        $this->override = static fn(RequestInterface $request): ?array => str_ends_with($request->getUri()->getPath(), '/values:batchGet') ? [200, []] : $transport($request);
        $this->failure('remote_response', $client->productionRows(...));
        $this->override = $transport;

        $inspect = static function ($stream) use ($media): void {
            self::assertSame($media, (string)$stream);
        };
        $client->inspectQueueArtifact($record, $run, 'evidence', $inspect);
        $this->failure('changed', fn() => $client->inspectQueueArtifact(
            ['version' => '8'] + $record,
            $run,
            'evidence',
            $inspect,
        ));
        $this->failure('target', fn() => $client->download('evidence-one', 'unexpected.zip'));
        $this->failure('target', fn() => $client->inspectQueueArtifact(
            ['id' => 'https://example.invalid'] + $record,
            $run,
            'evidence',
            $inspect,
        ));
        $writer = 'other@example.invalid';
        $this->failure('queue_artifact_principal', fn() => $client->inspectQueueArtifact(
            $record,
            $run,
            'evidence',
            $inspect,
        ));
        $writer = 'worker@example.invalid';
        $wrongParent = true;
        $this->failure('target', fn() => $client->inspectQueueArtifact($record, $run, 'evidence', $inspect));
        self::assertSame(0, $this->patches);
    }

    /** @return iterable<string,array{string,string,array<string,mixed>,bool,?string}> */
    public static function completionAcquisitionCases(): iterable
    {
        yield 'listing 10 then 11 then 12' => ['11', '12', [], false, null];
        yield 'listing 10 then 9' => ['9', '9', [], false, 'changed'];
        yield 'media 11 then 10' => ['11', '10', [], false, 'changed'];
        foreach (
            ['owner' => ['owners' => [['emailAddress' => 'other@example.invalid']]],
            'writer' => ['lastModifyingUser' => ['emailAddress' => 'other@example.invalid']],
            'name' => ['name' => 'other-completion.zip'], 'parent' => ['parents' => ['processed']],
            'environment' => ['properties' => ['workbooks_environment' => 'production']]] as $label => $change
        ) {
            foreach ([false, true] as $after) {
                $category = match ($label) {
                    'owner', 'writer' => 'queue_artifact_principal',
                    'environment' => 'environment',
                    default => 'target',
                };
                yield $label . ($after ? ' after media' : ' before media') => ['11', '12', $change, $after, $category];
            }
        }
    }

    #[DataProvider('completionAcquisitionCases')]
    public function testCompletionDownloadRechecksQueueIdentityAndLatestVersion(
        string $before,
        string $after,
        array $change,
        bool $mutateAfter,
        ?string $category,
    ): void {
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_owner_email' => 'owner@example.invalid', 'queue_worker_email' => 'worker@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
        ]);
        $run = 'run-' . str_repeat('a', 32);
        $listed = ['id' => 'package1', 'version' => '10', 'mimeType' => DriveSettings::ZIP,
            'sha256Checksum' => hash('sha256', self::PENDING), 'size' => strlen(self::PENDING)];
        $transferred = false;
        $this->override = static function (RequestInterface $request) use (
            $run,
            $listed,
            $before,
            $after,
            $change,
            $mutateAfter,
            &$transferred,
        ): ?array {
            if (basename($request->getUri()->getPath()) !== 'package1') {
                return null;
            }
            if (str_starts_with($request->getUri()->getQuery(), 'alt=media')) {
                $transferred = true;

                return [200, self::PENDING];
            }
            $mutation = $transferred === $mutateAfter ? $change : [];

            return [200, $mutation + ['version' => $transferred ? $after : $before,
                'size' => (string)$listed['size'], 'name' => $run . '-completion.zip', 'parents' => ['pending'],
                'trashed' => false, 'owners' => [['emailAddress' => 'worker@example.invalid']],
                'lastModifyingUser' => ['emailAddress' => 'worker@example.invalid']] + $listed];
        };
        $this->write($this->work . '/in-completion.zip', 'last good');
        $download = fn() => $this->client()->download('package1', 'completion.zip', true, $listed, $run);
        if ($category === null) {
            self::assertSame('12', $download()['version']);
            self::assertSame(self::PENDING, file_get_contents($this->work . '/in-completion.zip'));
        } else {
            $this->failure($category, $download);
            self::assertSame('last good', file_get_contents($this->work . '/in-completion.zip'));
        }
        self::assertSame(0, $this->patches);
    }

    public function testFixedQueueReadBackRejectsRollbackAndUnmanagedWrites(): void
    {
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_owner_email' => 'owner@example.invalid', 'queue_worker_email' => 'worker@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
        ]);
        $media = '{}';
        $version = 1;
        $lost = true;
        $readBackFails = false;
        $changedMedia = false;
        $googleUnavailable = false;
        $applyWrite = true;
        $updates = 0;
        $this->override = static function (RequestInterface $request) use (
            &$media,
            &$version,
            &$lost,
            &$updates,
            &$readBackFails,
            &$changedMedia,
            &$googleUnavailable,
            &$applyWrite,
        ): ?array {
            $id = basename($request->getUri()->getPath());
            if ($id === 'requests') {
                if ($googleUnavailable) {
                    return [503, 'private response'];
                }

                return [200, ['id' => $id, 'trashed' => false, 'parents' => ['exchange'],
                    'mimeType' => DriveSettings::FOLDER]];
            }
            if ($id !== 'fixed-queue') {
                return null;
            }
            if ($request->getMethod() === 'PATCH') {
                self::assertSame('Bearer fixture-write', $request->getHeaderLine('Authorization'));
                self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
                $updates++;
                if ($applyWrite) {
                    $media = (string)$request->getBody();
                    $version++;
                    $changedMedia = true;
                }

                return [$lost ? 503 : 200, '{}'];
            }
            if (str_starts_with($request->getUri()->getQuery(), 'alt=media')) {
                if ($readBackFails && $changedMedia) {
                    $changedMedia = false;

                    return [200, 'partial'];
                }

                $version++;

                return [200, $media];
            }

            return [200, [
                'id' => $id, 'trashed' => false, 'parents' => ['requests'], 'name' => 'queue.json',
                'mimeType' => DriveSettings::JSON, 'version' => (string)$version, 'size' => (string)strlen($media),
                'sha256Checksum' => hash('sha256', $media),
            ]];
        };
        $client = $this->client();
        $queue = new QueuePublication($this->work, $client);
        $projection = ['environment' => 'staging', 'generation' => 'fixture', 'active' => null, 'entries' => []];
        $this->failure('queue_managed', fn() => $client->update('queue'));
        $first = $queue->sync($projection);
        self::assertSame(1, $first['number']);
        self::assertSame(hash('sha256', $media), $first['sha256']);
        self::assertSame($first, $queue->sync($projection));
        self::assertSame(1, $updates);
        $original = $media;
        $journal = file_get_contents($this->work . '/queue-publication.json');
        $version++;
        self::assertSame($first, $queue->sync($projection));
        self::assertSame(
            json_decode($journal, true)['confirmed'],
            json_decode(file_get_contents($this->work . '/queue-publication.json'), true)['confirmed'],
        );
        self::assertSame(1, $updates);
        $lost = false;
        $changedMedia = false;
        $readBackFails = true;
        $next = ['active' => 'request'] + $projection;
        self::assertTrue($this->failure('integrity', fn() => $queue->sync($next))->updateUnconfirmed);
        $readBackFails = false;
        $version++;
        $resumed = new QueuePublication($this->work, $this->client());
        self::assertSame(2, $resumed->sync($next)['number']);
        self::assertSame(2, $updates);
        $this->failure('queue_generation', fn() => $queue->sync(['generation' => 'different'] + $projection));
        $old = file_get_contents($this->work . '/queue-publication.json');
        $batch = ['format' => 'aut-drive-queue-2', 'generation' => 'second', 'previous_generation' => 'fixture',
            'environment' => 'staging', 'state' => 'READY'];
        $this->failure('queue_generation', fn() => $queue->sync(['previous_generation' => 'other'] + $batch));
        $googleUnavailable = true;
        self::assertTrue($this->failure('transport', fn() => $queue->sync($batch))->retryable);
        self::assertSame(2, $updates);
        $googleUnavailable = false;
        $lost = true;
        $applyWrite = false;
        self::assertTrue($this->failure('transport', fn() => $queue->sync($batch))->retryable);
        self::assertSame(3, $updates);
        $applyWrite = true;
        $lost = false;
        $published = $queue->sync($batch);
        self::assertSame($published, $queue->sync($batch));
        self::assertSame('aut-drive-queue-2', json_decode($media, true)['format']);
        self::assertSame($old, file_get_contents($this->work . '/queue-publication.json'));
        self::assertSame($media, file_get_contents($this->work . '/batch-queue-1.json'));
        $version++;
        $media = $original;
        $this->failure('queue_publication', fn() => $queue->sync($projection));
        $this->failure('queue_publication', fn() => $queue->sync($batch));
        self::assertSame(4, $updates);
    }

    /** Exercise a freshly generated MySQL archive using the same fixture transport as the isolated Drive cases. */
    protected function assertMysqlArchiveUpdate(Connection $db): void
    {
        $this->profile(['support_enabled' => '1']);
        $settings = DriveSettings::load($this->private, 'staging');
        $run = new DriveRun($this->private, 'staging');
        $this->disconnect = true;
        $result = $run->exclusive(fn(): array => SupportRefresh::run(
            $settings,
            $run,
            $this->work,
            static fn(): Connection => $db,
            $this->client(...),
            function (array $manifest): void {
                self::assertFileExists($this->work . '/' . SupportRefresh::PENDING);
                self::assertSame(self::PENDING, file_get_contents($this->work . '/support.zip'));
                self::assertGreaterThan(0, $manifest['counts']['questions']);
            },
        ));

        self::assertSame('reconciled', $result['result']);
        self::assertSame(1, $this->patches);
        self::assertFileDoesNotExist($this->work . '/' . SupportRefresh::PENDING);
        $archive = $this->work . '/support.zip';
        self::assertSame($this->results, file_get_contents($archive));
        self::assertSame(hash('sha256', $this->results), $result['file']['sha256Checksum']);
        $manifest = SupportArchive::verify($archive, 'staging', $settings->maxBytes());
        self::assertSame($manifest['comparison_digest'], $result['comparison_digest']);
    }

    protected function supportCandidate(string $pending, string $id, string $age = '-1 minute'): void
    {
        $time = new DateTimeImmutable($age, new DateTimeZone('UTC'));
        $authoring = '{"format":"authoring-1","questions":[]}';
        $coverage = '{"format":"coverage-1"}';
        $authoringHash = hash('sha256', $authoring);
        $coverageHash = hash('sha256', $coverage);
        $manifest = [
            'format' => SupportArchive::FORMAT,
            'snapshot_id' => $id,
            'environment' => 'staging',
            'acquired_at' => $time->format('Y-m-d\TH:i:s.u\Z'),
            'generated_at' => $time->modify('+1 second')->format('Y-m-d\TH:i:s.u\Z'),
            'counts' => ['questions' => 0, 'logical_questions' => 0, 'inclusions' => 0, 'published_active_inclusions' => 0],
            'files' => [
                SupportArchive::AUTHORING => ['size' => strlen($authoring), 'sha256' => $authoringHash],
                SupportArchive::COVERAGE => ['size' => strlen($coverage), 'sha256' => $coverageHash],
            ],
            'comparison_digest' => SupportArchive::comparisonDigest($authoringHash, $coverageHash),
        ];
        $zip = new ZipArchive();
        self::assertTrue($zip->open($pending, ZipArchive::CREATE));
        self::assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($zip->addFromString(SupportArchive::AUTHORING, $authoring));
        self::assertTrue($zip->addFromString(SupportArchive::COVERAGE, $coverage));
        self::assertTrue($zip->close());
        self::assertTrue(chmod($pending, 0600));
    }

    public function testStagingDeploymentPreservesRemoteOriginalsWithoutRemoteWrites(): void
    {
        require_once ROOT . '/bin/deploy-staging-aut.php';
        $this->profile([
            'queue_enabled' => '1', 'queue_file_id' => 'fixed-queue', 'queue_sheet_id' => 'owner-sheet',
            'queue_worker_email' => 'worker@example.invalid', 'queue_owner_email' => 'owner@example.invalid',
            'request_folder_id' => 'requests', 'evidence_folder_id' => 'evidence', 'processed_folder_id' => 'processed',
            'legacy_results_sheet_id' => 'old-results', 'results_sheet_id' => 'display', 'results_tab_id' => '42',
        ]);
        $version = '1';
        $legacy = 'old Results';
        $production = 'Profiles and Allocations';
        $extra = false;
        $corrupt = false;
        $results = [];
        $this->override = static function (RequestInterface $request) use (&$version, &$extra, &$corrupt, &$legacy, &$production, &$results): ?array {
            if ($request->getMethod() === 'POST') {
                self::assertSame(DriveSettings::TOKEN_URI, (string)$request->getUri());

                return null;
            }
            self::assertSame('GET', $request->getMethod());
            $uri = $request->getUri();
            parse_str($uri->getQuery(), $query);
            $id = basename($uri->getPath());
            if ($uri->getHost() === 'sheets.googleapis.com') {
                if (str_ends_with($uri->getPath(), '/values:batchGet')) {
                    return [200, ['valueRanges' => [['values' => [[$production]]]]]];
                }

                return [200, ['values' => [[str_contains((string)$uri, 'Results%21') ? $legacy : 'fixture sheet']]]];
            }
            if ($id === 'files') {
                return [200, ['files' => match ($query['q']) {
                    "'evidence' in parents and trashed = false" =>
                        array_merge([['id' => 'original']], $extra ? [['id' => 'late']] : []),
                    "'pending' in parents and trashed = false" => array_map(
                        static fn(string $id): array => ['id' => $id, 'name' => $results[$id]['name']],
                        array_keys($results),
                    ),
                    default => [],
                }]];
            }
            if (($query['alt'] ?? '') === 'media') {
                return [200, $corrupt ? 'changed' : 'original bytes'];
            }
            $folder = in_array($id, ['pending', 'processed', 'evidence'], true);
            $sheet = in_array($id, ['owner-sheet', 'display', 'old-results'], true);

            return [200, ($results[$id] ?? []) + [
                'id' => $id, 'name' => $id, 'trashed' => false, 'version' => $version,
                'parents' => [match ($id) {
                    'pending', 'processed', 'evidence' => 'exchange',
                    'fixed-queue', 'owner-sheet', 'display', 'old-results' => 'requests',
                    'support' => 'support-folder', 'results' => 'results-folder',
                    default => 'evidence',
                }],
                'mimeType' => $folder ? DriveSettings::FOLDER
                    : ($sheet ? 'application/vnd.google-apps.spreadsheet' : DriveSettings::ZIP),
                'size' => (string)strlen('original bytes'), 'sha256Checksum' => hash('sha256', 'original bytes'),
            ]];
        };
        $reflection = new ReflectionClass(StagingAutPreservation::class);
        $preserver = $reflection->newInstanceWithoutConstructor();
        $output = $this->private . '/deploy-aut';
        self::assertTrue(mkdir($output, 0700));
        foreach (
            [
            'root' => $this->private . '/staging.workbooks', 'private' => $this->private, 'output' => $output,
            'admit' => static function (): void {
            }, 'send' => $this->send(...),
            ] as $key => $value
        ) {
            $reflection->getProperty($key)->setValue($preserver, $value);
        }
        $this->write($this->private . '/aut-queue-state.json', '{}');
        $originalRef = ProductionSnapshot::preserve($this->private, ['allocation' => []]);
        $originalPath = $this->private . '/aut-production-' . $originalRef['sha256'] . '.json';
        $this->write($this->private . '/aut-backup.sql', 'excluded old backup');
        $this->write($this->private . '/aut-helper.php', 'excluded script');
        $this->write($this->work . '/arbitrary-backup.zip', 'excluded duplicate');
        chmod($this->private . '/aut-queue-state.json', 0640);
        $sources = (new ReflectionMethod($preserver, 'sources'))->invoke($preserver);
        self::assertArrayHasKey($this->private . '/aut-queue-state.json', $sources);
        self::assertArrayHasKey($originalPath, $sources);
        self::assertSame($originalRef['sha256'], hash_file('sha256', $originalPath));
        foreach (['aut-backup.sql', 'aut-helper.php', 'drive-service-account.json', 'drive.json'] as $excluded) {
            self::assertArrayNotHasKey($this->private . '/' . $excluded, $sources);
        }
        self::assertArrayNotHasKey($this->work . '/arbitrary-backup.zip', $sources);
        self::assertSame(0640, fileperms($this->private . '/aut-queue-state.json') & 0777);
        $remote = new ReflectionMethod($preserver, 'remote');
        $record = $remote->invoke($preserver, true);
        self::assertCount(7, $record['files']);
        self::assertSame('original bytes', file_get_contents($output . '/blob-' . hash('sha256', 'original bytes')));
        self::assertSame($record, $remote->invoke($preserver, false));
        $production = 'changed allocation weight';
        self::assertNotSame($record, $remote->invoke($preserver, false));
        $production = 'Profiles and Allocations';
        $legacy = 'changed legacy rows';
        self::assertNotSame($record, $remote->invoke($preserver, false));
        $legacy = 'old Results';
        $version = '2';
        self::assertNotSame($record, $remote->invoke($preserver, false));
        $version = '1';
        $extra = true;
        self::assertNotSame($record, $remote->invoke($preserver, false));
        $extra = false;

        $results = [
            'adopted' => ['name' => 'aut018-73a387eb-63ea-4b8d-a56a-dbc574dd9b6f-result.zip', 'parents' => ['pending']],
            'unadopted' => ['name' => 'aut018-61dd3033-c447-4e82-be4d-5b77b5249c8c-result.zip',
                'parents' => ['pending'], 'size' => '999999999'],
        ];
        $submissions = ['adopted' => $results['adopted']];
        $this->history = [];
        $record = $remote->invoke($preserver, true, $submissions);
        self::assertSame(['adopted'], $record['folders']['pending']);
        self::assertArrayHasKey('adopted', $record['files']);
        self::assertArrayNotHasKey('unadopted', $record['files']);
        self::assertSame(6, count(array_filter(
            $this->history,
            static fn(string $request): bool => $request === 'GET /drive/v3/files',
        )));
        // Changing or removing a late submission cannot invalidate a previously captured generation.
        $results['unadopted']['version'] = '8';
        self::assertSame($record, $remote->invoke($preserver, false, $submissions));
        unset($results['unadopted']);
        self::assertSame($record, $remote->invoke($preserver, false, $submissions));
        $results['adopted']['version'] = '8';
        self::assertNotSame($record, $remote->invoke($preserver, false, $submissions));
        $corrupt = true;
        $this->expectException(RuntimeException::class);
        $remote->invoke($preserver, false, $submissions);
    }

    protected function client(): DriveClient
    {
        $settings = DriveSettings::load($this->private, 'staging');
        $files = new DriveFiles($this->work);
        $run = new DriveRun($this->private, 'staging');
        $http = new DriveHttp($settings, $files, $run->admit(...), $this->send(...));

        return new DriveClient(
            $settings,
            $http,
            new DriveTokens($settings->credentials($this->private), $http),
            $files,
            $run->admit(...),
        );
    }

    /** @return list<string> */
    private function scopes(): array
    {
        return array_values(array_intersect($this->history, [DriveTokens::READ, DriveTokens::WRITE]));
    }

    /** @return array{int,int} */
    private function send(RequestInterface $request, int $timeout, Closure $write): array
    {
        self::assertGreaterThan(0, $timeout);
        self::assertLessThanOrEqual(20000, $timeout);
        $path = $request->getUri()->getPath();
        parse_str($request->getUri()->getQuery(), $query);
        $method = $request->getMethod();
        $this->history[] = $method . ' ' . $path;
        if ($this->override !== null) {
            $override = ($this->override)($request);
            if ($override !== null) {
                [$status, $body] = $override;
                $write(is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));

                return [$status, 0];
            }
        }

        if ($method === 'POST') {
            self::assertSame(DriveSettings::TOKEN_URI, (string)$request->getUri());
            parse_str((string)$request->getBody(), $credentials);
            self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $credentials['grant_type']);
            $jwt = JWT::decode($credentials['assertion'], new Key($this->publicKey, 'RS256'));
            self::assertSame(DriveSettings::TOKEN_URI, $jwt->aud);
            self::assertSame(self::EMAIL, $jwt->iss);
            self::assertContains($jwt->scope, [
                DriveTokens::READ, DriveTokens::WRITE, 'https://www.googleapis.com/auth/spreadsheets',
            ]);
            $this->history[] = $jwt->scope;
            $write(json_encode([
                'token_type' => 'Bearer', 'expires_in' => 3600,
                'access_token' => $jwt->scope === DriveTokens::READ ? 'fixture-read' : 'fixture-write',
            ], JSON_THROW_ON_ERROR));

            return [200, 0];
        }

        $id = basename($path);
        if ($method === 'PATCH') {
            self::assertContains($id, ['support', 'results']);
            self::assertSame(
                'https://www.googleapis.com/upload/drive/v3/files/' . $id . '?uploadType=media&supportsAllDrives=true',
                (string)$request->getUri(),
            );
            self::assertSame('Bearer fixture-write', $request->getHeaderLine('Authorization'));
            self::assertSame($id === 'support' ? DriveSettings::ZIP : DriveSettings::JSON, $request->getHeaderLine('Content-Type'));
            $this->patches++;
            if ($this->commit) {
                $this->results = (string)$request->getBody();
                $this->version++;
            }
            if ($this->disconnect) {
                throw new RuntimeException('transport failure with secret details');
            }
            $write('{}');

            return [200, 0];
        }

        self::assertSame('GET', $method);
        self::assertSame('Bearer fixture-read', $request->getHeaderLine('Authorization'));
        if ($id === 'files') {
            self::assertSame("'pending' in parents and trashed = false", $query['q']);
            $value = isset($query['pageToken'])
                ? ['files' => [$this->record('package2')]]
                : ['files' => [$this->record('package1')], 'nextPageToken' => 'next+/='];
            if (isset($query['pageToken'])) {
                self::assertSame('next+/=', $query['pageToken']);
            }
        } elseif (($query['alt'] ?? '') === 'media') {
            $value = $this->bytes($id);
        } else {
            $value = $this->record($id);
        }
        $write(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR));

        return [200, 0];
    }

    /** @return array<string,mixed> */
    protected function record(string $id): array
    {
        $meta = ['id' => $id, 'trashed' => false];
        if ($this->properties !== null) {
            $meta['properties'] = $this->properties;
        }
        if ($id === 'exchange') {
            return $meta + ['mimeType' => DriveSettings::FOLDER];
        }
        if (in_array($id, ['support-folder', 'pending', 'results-folder'], true)) {
            return $meta + ['mimeType' => DriveSettings::FOLDER, 'parents' => ['exchange']];
        }
        $parent = match ($id) {
            'support' => 'support-folder',
            'results' => 'results-folder',
            default => 'pending',
        };
        $bytes = $this->bytes($id);

        return $meta + [
            'size' => (string)strlen($bytes), 'sha256Checksum' => hash('sha256', $bytes),
            'mimeType' => $id === 'results' ? DriveSettings::JSON : DriveSettings::ZIP,
            'parents' => [$parent], 'version' => (string)$this->version,
            'name' => $id === 'results' ? 'results.json' : ($id === 'support' ? 'support.zip' : 'queued.zip'),
        ];
    }

    private function bytes(string $id): string
    {
        return in_array($id, ['support', 'results'], true) ? $this->results : self::PENDING;
    }

    /** @param array<string,string> $override Override synthetic profile values. */
    protected function profile(array $override = []): void
    {
        $this->write($this->private . '/drive.json', json_encode($override + [
            'environment' => 'staging', 'enabled' => '1', 'service_account_email' => self::EMAIL,
            'exchange_folder_id' => 'exchange', 'pending_folder_id' => 'pending',
            'support_folder_id' => 'support-folder', 'results_folder_id' => 'results-folder',
            'support_file_id' => 'support', 'results_file_id' => 'results',
        ], JSON_THROW_ON_ERROR));
    }

    protected function write(string $path, string $bytes): void
    {
        $mask = umask(0077);
        try {
            self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
            self::assertTrue(chmod($path, 0600));
        } finally {
            umask($mask);
        }
    }

    protected function failure(string $category, Closure $operation): DriveFailure
    {
        try {
            $operation();
            self::fail('Expected Drive failure ' . $category);
        } catch (DriveFailure $failure) {
            self::assertSame($category, $failure->category);

            return $failure;
        }
    }
}
