<?php
declare(strict_types=1);

namespace App\Service\Account;

use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use function Cake\Core\env;

/**
 * @phpstan-type Policy array{id:int,kind:string,version:string,effective_from:string,reconsent:bool,hash:string}
 */
final class MemberPolicies
{
    private const TYPES = ['PRIVACY', 'TERMS'];

    /** Use the application authentication database. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Read the effective timeline, ordered consistently when multiple versions share an effective time.
     *
     * @param bool $lock Acquire a current read under the sign-in or authorization transaction.
     * @return list<Policy>
     */
    public function timeline(bool $lock = false): array
    {
        $rows = $this->db->execute(
            "SELECT id, policy_type, version_no, effective_from, requires_reconsent, HEX(content_hash) AS hash
             FROM policy_versions WHERE policy_type IN ('TERMS','PRIVACY') AND effective_from<=UTC_TIMESTAMP(6)
             ORDER BY policy_type, effective_from DESC, id DESC" . ($lock ? ' FOR SHARE' : ''),
        )->fetchAll('assoc');
        $policies = [];
        foreach ($rows as $row) {
            $flag = (string)$row['requires_reconsent'];
            if (
                !in_array($row['policy_type'], self::TYPES, true)
                || !in_array($flag, ['0', '1'], true)
                || (string)$row['version_no'] === '' || (int)$row['id'] < 1
                || !MemberSessions::validDate($row['effective_from'])
                || !preg_match('/\\A[0-9A-F]{64}\\z/', (string)$row['hash'])
            ) {
                throw new MemberAuthException(MemberAuthStatus::CorruptState);
            }
            $policies[] = [
                'id' => (int)$row['id'], 'kind' => $row['policy_type'], 'version' => (string)$row['version_no'],
                'effective_from' => (string)$row['effective_from'], 'reconsent' => $flag === '1',
                'hash' => strtolower((string)$row['hash']),
            ];
        }

        return $policies;
    }

    /**
     * Resolve both active documents and verify the exact bytes served by the consent screen.
     *
     * @param list<Policy> $timeline Effective versions, newest first per kind.
     * @return array<string,Policy>
     */
    public function current(array $timeline): array
    {
        $current = [];
        foreach ($timeline as $policy) {
            $current[$policy['kind']] ??= $policy;
        }
        if (!isset($current['TERMS'], $current['PRIVACY'])) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }
        foreach ($current as $policy) {
            $this->document($policy['hash']);
        }

        return $current;
    }

    /**
     * An explicit consent to a newer version also covers the latest preceding material change.
     *
     * @param int $memberId Member ID.
     * @param list<Policy> $timeline Effective versions, newest first per kind.
     * @param bool $lock Read current consents under member lock.
     */
    public function hasConsent(int $memberId, array $timeline, bool $lock): bool
    {
        ReleaseMode::requireMember();
        $accepted = $this->db->execute(
            'SELECT policy_version_id FROM member_consents WHERE member_id=?' . ($lock ? ' FOR SHARE' : ''),
            [$memberId],
        )->fetchAll('num');
        $ids = array_fill_keys(array_map('intval', array_column($accepted, 0)), true);
        $consented = [];
        $required = [];
        foreach ($timeline as $policy) {
            $kind = $policy['kind'];
            if (!isset($required[$kind])) {
                $consented[$kind] = isset($ids[$policy['id']]) || ($consented[$kind] ?? false);
                if ($policy['reconsent']) {
                    $required[$kind] = true;
                }
            }
        }

        return ($consented['TERMS'] ?? false) && ($consented['PRIVACY'] ?? false);
    }

    /** Load the immutable UTF-8 document named after its SHA-256 digest. */
    public function document(string $hash): string
    {
        $root = (string)env('MEMBER_POLICY_ROOT', ROOT . '/resources/policies');
        if ($root === '' || !preg_match('/\\A[0-9a-f]{64}\\z/', $hash)) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }
        // phpcs:ignore Generic.PHP.NoSilencedErrors
        $document = @file_get_contents($root . DIRECTORY_SEPARATOR . $hash . '.txt');
        if ($document === false) {
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        }
        if (
            $document === '' || !mb_check_encoding($document, 'UTF-8')
            || !hash_equals($hash, hash('sha256', $document))
        ) {
            throw new MemberAuthException(MemberAuthStatus::CorruptState);
        }

        return $document;
    }
}
