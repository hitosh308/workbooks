<?php
declare(strict_types=1);

namespace App\Service\Drive;

use RuntimeException;
use WorkbooksPrivateJson;

final class DriveSettings
{
    public const ZIP = 'application/zip';
    public const JSON = 'application/json';
    public const FOLDER = 'application/vnd.google-apps.folder';
    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    private const FOLDER_ID_FIELDS = [
        'exchange_folder_id', 'support_folder_id', 'pending_folder_id', 'results_folder_id',
    ];
    private const QUEUE_FOLDERS = ['request_folder_id', 'evidence_folder_id', 'processed_folder_id'];
    private const QUEUE_IDS = [...self::QUEUE_FOLDERS, 'queue_sheet_id', 'queue_file_id'];
    private const AUT017_IDS = ['aut017_queue_file_id', 'aut017_requests_file_id'];
    private const ID_FIELDS = [...self::FOLDER_ID_FIELDS, 'support_file_id', 'results_file_id'];

    /** @param array<string,string> $values Private Drive settings. */
    private function __construct(public readonly string $environment, private readonly array $values)
    {
    }

    /** Load the enabled private profile and check it against the counterpart when present. */
    public static function load(string $private, string $environment, ?string $otherPrivate = null): self
    {
        $file = $private . '/drive.json';
        try {
            WorkbooksPrivateJson::directory($private);
            if (!self::exists($file)) {
                throw new DriveFailure('disabled');
            }
            [$values] = WorkbooksPrivateJson::read($file);
            if (($values['environment'] ?? '') !== $environment) {
                throw new DriveFailure('environment');
            }
            if (($values['enabled'] ?? '0') === '0') {
                throw new DriveFailure('disabled');
            }
            $settings = new self($environment, $values);
            $settings->validate();
            if ($otherPrivate !== null && self::exists($otherPrivate . '/drive.json')) {
                WorkbooksPrivateJson::directory($otherPrivate);
                [$other] = WorkbooksPrivateJson::read($otherPrivate . '/drive.json');
                $settings->checkOtherEnvironment($other);
            }

            return $settings;
        } catch (DriveFailure $failure) {
            throw $failure;
        } catch (RuntimeException) {
            throw new DriveFailure('private_configuration');
        }
    }

    /** Reject malformed profiles and overlapping IDs before making requests. */
    private function validate(): void
    {
        if (
            ($this->values['enabled'] ?? '') !== '1'
            || !preg_match('/\A[a-z0-9_-]+@[a-z0-9.-]+\.iam\.gserviceaccount\.com\z/', $this->email())
        ) {
            throw new DriveFailure('configuration');
        }
        $ids = [];
        $fields = self::ID_FIELDS;
        if (array_intersect_key($this->values, array_flip(self::QUEUE_IDS))) {
            $fields = [...$fields, ...self::QUEUE_IDS];
        }
        if (array_intersect_key($this->values, array_flip(self::AUT017_IDS))) {
            $fields = [...$fields, ...self::AUT017_IDS];
        }
        if (isset($this->values['results_sheet_id']) || isset($this->values['results_tab_id'])) {
            $fields[] = 'results_sheet_id';
            $this->resultsSheetUrl();
        }
        foreach ($fields as $field) {
            $id = $this->id($field);
            if (!self::validId($id) || isset($ids[$id])) {
                throw new DriveFailure('configuration');
            }
            $ids[$id] = true;
        }
        foreach (self::AUT017_IDS as $field) {
            if ($this->id($field) !== '' && $this->id($field) === $this->id('legacy_results_sheet_id')) {
                throw new DriveFailure('configuration');
            }
        }
        $input = $this->id('approved_input_file_id');
        if (
            !in_array($this->values['approved_production_enabled'] ?? '0', ['0', '1'], true)
            || !in_array($this->id('aut017_enabled'), ['', '0', '1'], true)
            || !in_array($this->id('aut018_request_enabled'), ['', '0', '1'], true)
            || ($this->singleRequestEnabled() && ($this->environment !== 'staging' || !$this->aut017Enabled()))
            || ($this->id('aut017_enabled') === '1' && !isset($this->values['aut017_queue_file_id']))
            || ($input !== '' && (!self::validId($input) || isset($ids[$input])))
            || ($this->approvedProductionEnabled() && ($this->environment !== 'staging' || $input === ''))
        ) {
            throw new DriveFailure('configuration');
        }
        $this->limit('max_bytes', 33554432, 104857600);
        $this->limit('timeout_seconds', 20, 60);
        $this->limit('run_timeout_seconds', 120, 600);
        $this->limit('max_attempts', 3, 4);
        $this->limit('max_pages', 10, 100);
    }

    /** @param array<string,string> $other Settings read from the counterpart's fixed private root. */
    private function checkOtherEnvironment(array $other): void
    {
        $expected = $this->environment === 'staging' ? 'production' : 'staging';
        if (($other['environment'] ?? '') !== $expected || ($other['service_account_email'] ?? '') === $this->email()) {
            throw new DriveFailure('environment');
        }
        $fields = [
            ...self::ID_FIELDS, ...self::QUEUE_IDS, ...self::AUT017_IDS,
            'results_sheet_id', 'approved_input_file_id',
        ];
        foreach (self::AUT017_IDS as $field) {
            if (
                ($this->id($field) !== '' && ($other['legacy_results_sheet_id'] ?? '') === $this->id($field))
                || (($other[$field] ?? '') !== '' && $other[$field] === $this->id('legacy_results_sheet_id'))
            ) {
                throw new DriveFailure('environment');
            }
        }
        foreach ($fields as $field) {
            foreach ($fields as $otherField) {
                if ($this->id($field) !== '' && ($other[$otherField] ?? '') === $this->id($field)) {
                    throw new DriveFailure('environment');
                }
            }
        }
    }

    /** @return array<string,string> Only fields used for service-account OAuth signing. */
    public function credentials(string $private): array
    {
        try {
            [$key] = WorkbooksPrivateJson::read($private . '/drive-service-account.json');
        } catch (RuntimeException) {
            throw new DriveFailure('private_configuration');
        }
        if (($key['client_email'] ?? '') !== $this->email()) {
            throw new DriveFailure('environment');
        }
        $pem = $key['private_key'] ?? '';
        if (
            ($key['type'] ?? '') !== 'service_account' || ($key['token_uri'] ?? '') !== self::TOKEN_URI
            || !preg_match('/\A[0-9a-f]{40}\z/', $key['private_key_id'] ?? '')
            || !str_starts_with($pem, "-----BEGIN PRIVATE KEY-----\n")
        ) {
            throw new DriveFailure('credentials');
        }

        return array_intersect_key($key, array_flip(['client_email', 'private_key', 'private_key_id']));
    }

    /** Read an ID from the validated profile. */
    public function id(string $field): string
    {
        return $this->values[$field] ?? '';
    }

    /** @return array{id:string,parent:string,name:string,mime:string} */
    public function writable(string $role): array
    {
        return match ($role) {
            'support' => [
                'id' => $this->id('support_file_id'), 'parent' => $this->id('support_folder_id'),
                'name' => 'support.zip', 'mime' => self::ZIP,
            ],
            'results' => [
                'id' => $this->id('results_file_id'), 'parent' => $this->id('results_folder_id'),
                'name' => 'results.json', 'mime' => self::JSON,
            ],
            'queue' => $this->queueTarget(),
            'aut017-queue', 'aut017-requests' => $this->aut017Target($role),
            'approved-input' => [
                'id' => $this->id('approved_input_file_id'), 'parent' => $this->id('request_folder_id'),
                'name' => 'production-input.zip', 'mime' => self::ZIP,
            ],
            default => throw new DriveFailure('target'),
        };
    }

    /** @return array{id:string,parent:string,name:string,mime:string} */
    private function queueTarget(): array
    {
        $this->requireQueue();

        return [
            'id' => $this->id('queue_file_id'), 'parent' => $this->id('request_folder_id'),
            'name' => 'queue.json', 'mime' => self::JSON,
        ];
    }

    /** Require a separate opt-in for the DB-driven route. */
    public function requireAut017(): void
    {
        if (!$this->aut017Enabled()) {
            throw new DriveFailure('aut017_disabled');
        }
    }

    /** Select the operating route without discarding the legacy preservation configuration. */
    public function aut017Enabled(): bool
    {
        return $this->id('aut017_enabled') === '1';
    }

    /** Select the single-ZIP format for new staging issues only. */
    public function singleRequestEnabled(): bool
    {
        return $this->id('aut018_request_enabled') === '1';
    }

    /** Gate legacy writes under deploy.lock, even when Drive transport is disabled. */
    public static function requireLegacyWrite(string $private, string $environment, string $command): void
    {
        $writes = [
            'update', 'refresh-support', 'register-package', 'resend-results',
            'queue-initialize', 'queue-tick', 'queue-register', 'queue-hold', 'queue-resume',
            'queue-recover-aut-req-011', 'production-config-apply', 'production-config-rollback',
            'production-config-queue',
        ];
        if (!in_array($command, $writes, true) || !self::exists($private . '/drive.json')) {
            return;
        }
        try {
            [$values] = WorkbooksPrivateJson::read($private . '/drive.json');
        } catch (RuntimeException) {
            throw new DriveFailure('private_configuration');
        }
        if (($values['environment'] ?? null) !== $environment) {
            throw new DriveFailure('environment');
        }
        if (!in_array($values['aut017_enabled'] ?? '0', ['', '0'], true)) {
            throw new DriveFailure('legacy_route_disabled');
        }
    }

    /** @return array{id:string,parent:string,name:string,mime:string} */
    private function aut017Target(string $role): array
    {
        $this->requireAut017();
        $queue = $role === 'aut017-queue';

        return [
            'id' => $this->id($queue ? 'aut017_queue_file_id' : 'aut017_requests_file_id'),
            'parent' => $this->id('support_folder_id'),
            'name' => $queue ? 'aut017-queue.json' : 'aut017-requests.zip',
            'mime' => $queue ? self::JSON : self::ZIP,
        ];
    }

    /** @return list<string> */
    public function writableRoles(): array
    {
        $roles = ['support', 'results'];
        if ($this->id('aut017_enabled') === '1') {
            array_push($roles, 'aut017-queue', 'aut017-requests');
        }
        if ($this->environment === 'staging' && ($this->values['queue_enabled'] ?? '0') === '1') {
            $roles[] = 'queue';
            if ($this->id('approved_input_file_id') !== '') {
                $roles[] = 'approved-input';
            }
        }

        return $roles;
    }

    /** Require a separate opt-in for the approved production route. */
    public function approvedProductionEnabled(): bool
    {
        return ($this->values['approved_production_enabled'] ?? '0') === '1';
    }

    /** Keep configured folder IDs out of file operations. */
    public function isFolderId(string $id): bool
    {
        return in_array($id, array_map($this->id(...), [...self::FOLDER_ID_FIELDS, ...self::QUEUE_FOLDERS]), true);
    }

    /** Only the admitted staging queue may read its fixed input range and scoped evidence. */
    public function requireQueue(): void
    {
        if (
            $this->environment !== 'staging' || ($this->values['queue_enabled'] ?? '0') !== '1'
            || $this->id('queue_sheet_id') === '' || $this->id('queue_file_id') === ''
            || !filter_var($this->id('queue_owner_email'), FILTER_VALIDATE_EMAIL)
            || !filter_var($this->id('queue_worker_email'), FILTER_VALIDATE_EMAIL)
            || strcasecmp($this->email(), $this->id('queue_owner_email')) === 0
            || strcasecmp($this->id('queue_worker_email'), $this->id('queue_owner_email')) === 0
            || strcasecmp($this->id('queue_worker_email'), $this->email()) === 0
        ) {
            throw new DriveFailure('queue_disabled');
        }
    }

    /** @return array<string,string> The identity of the queue's authorized Drive exchange. */
    public function queueScope(): array
    {
        return array_intersect_key($this->values, array_flip([
            ...self::ID_FIELDS, ...self::QUEUE_IDS, 'results_sheet_id', 'results_tab_id', 'queue_owner_email',
            'queue_worker_email', 'service_account_email',
        ]));
    }

    /** Only the configured ResultsV2 range and explicit numeric tab can be addressed. */
    public function resultsSheetUrl(bool $write = false): string
    {
        $this->requireQueue();
        $tab = $this->id('results_tab_id');
        if (
            !self::validId($this->id('results_sheet_id')) || !preg_match('/\A(?:0|[1-9]\d{0,9})\z/', $tab)
            || (int)$tab > 2147483647
        ) {
            throw new DriveFailure('configuration');
        }

        return 'https://sheets.googleapis.com/v4/spreadsheets/' . $this->id('results_sheet_id')
            . ($write ? ':batchUpdate'
                : '?ranges=ResultsV2%21A%3AT&fields=sheets(properties(sheetId,title),'
                    . 'data(rowData(values(userEnteredValue))))');
    }

    /** Read-only preservation of the explicitly configured legacy Results spreadsheet. */
    public function legacyResultsSheetUrl(): string
    {
        $this->requireQueue();

        if (!self::validId($this->id('legacy_results_sheet_id'))) {
            throw new DriveFailure('configuration');
        }

        return 'https://sheets.googleapis.com/v4/spreadsheets/' . $this->id('legacy_results_sheet_id')
            . '/values/Results%21A%3AP?valueRenderOption=FORMULA';
    }

    /** Bounded, read-only configuration tabs on the existing input spreadsheet. */
    public function profilesSheetUrl(): string
    {
        $this->requireQueue();

        return 'https://sheets.googleapis.com/v4/spreadsheets/' . $this->id('queue_sheet_id')
            . '/values:batchGet?ranges=Profiles&ranges=Allocations'
            . '&valueRenderOption=FORMULA';
    }

    /** Exact Google Sheets read endpoint. Formula rendering lets the receiver reject computed inputs. */
    public function queueSheetUrl(): string
    {
        $this->requireQueue();

        return 'https://sheets.googleapis.com/v4/spreadsheets/' . $this->id('queue_sheet_id')
            . '/values/Queue%21A%3AG?valueRenderOption=FORMULA';
    }

    /** Require the separate owner-controlled staging registration switch. */
    public function requireQueueRegistration(): void
    {
        $this->requireQueue();
        $this->requireRegistrationEnabled();
        if (($this->values['queue_registration_enabled'] ?? '0') !== '1') {
            throw new DriveFailure('registration_disabled');
        }
    }

    /** Allow a Drive ID to be used as a path segment and a list-query value. */
    public static function validId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id) === 1;
    }

    /** Enable automated support generation separately from the existing Drive commands. */
    public function requireSupportEnabled(): void
    {
        $enabled = $this->values['support_enabled'] ?? '0';
        if ($enabled !== '1') {
            throw new DriveFailure($enabled === '0' ? 'disabled' : 'configuration');
        }
    }

    /** Use the configured AUT-017 submitting principal, including a shared existing worker if configured. */
    public function aut017Submitter(): string
    {
        $email = $this->values['aut017_submitter_email'] ?? $this->id('queue_worker_email');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strtolower($email) !== $email) {
            throw new DriveFailure('configuration');
        }

        return $email;
    }

    /** Enable AUT-005 separately from AUT-002 and AUT-003. */
    public function requireRegistrationEnabled(): void
    {
        $enabled = $this->values['registration_enabled'] ?? '0';
        if ($enabled !== '1') {
            throw new DriveFailure($enabled === '0' ? 'registration_disabled' : 'configuration');
        }
    }

    /** Return the media limit in bytes. */
    public function maxBytes(): int
    {
        return $this->limit('max_bytes', 33554432, 104857600);
    }

    /** Return the per-request timeout in seconds. */
    public function timeout(): int
    {
        return $this->limit('timeout_seconds', 20, 60);
    }

    /** Return the end-to-end HTTP budget in seconds. */
    public function runTimeout(): int
    {
        return $this->limit('run_timeout_seconds', 120, 600);
    }

    /** Return the maximum attempts per read or token exchange. */
    public function attempts(): int
    {
        return $this->limit('max_attempts', 3, 4);
    }

    /** Return the maximum number of list pages. */
    public function maxPages(): int
    {
        return $this->limit('max_pages', 10, 100);
    }

    /** Validate a bounded positive integer from the flat private profile. */
    private function limit(string $field, int $default, int $maximum): int
    {
        $value = $this->values[$field] ?? (string)$default;
        if (!preg_match('/\A[1-9][0-9]{0,8}\z/', $value) || (int)$value > $maximum) {
            throw new DriveFailure('configuration');
        }

        return (int)$value;
    }

    /** Return the account bound to this environment. */
    private function email(): string
    {
        return $this->values['service_account_email'] ?? '';
    }

    /** Treat even a dangling marker or settings symlink as present. */
    public static function exists(string $path): bool
    {
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }
}
