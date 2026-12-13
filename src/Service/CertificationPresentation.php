<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use DateTimeImmutable;

final class CertificationPresentation
{
    /** Read the public catalog using the same connection as the selected version. */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * @return array<string,mixed>
     */
    public function profile(int $certification): array
    {
        return $this->db->execute(
            "SELECT p.* FROM certification_profiles p
            JOIN certifications c ON c.id=p.certification_id
            WHERE p.certification_id=? AND p.status='PUBLISHED' AND c.status='PUBLISHED'",
            [$certification],
        )->fetch('assoc') ?: [];
    }

    /**
     * @return array<string,mixed>
     */
    public function metrics(int $exam): array
    {
        return $this->db->execute(
            "SELECT p.* FROM exam_version_profiles p
            JOIN exam_versions e ON e.id=p.exam_version_id JOIN certifications c ON c.id=e.certification_id
            WHERE p.exam_version_id=? AND p.status='PUBLISHED' AND e.status='PUBLISHED' AND c.status='PUBLISHED'",
            [$exam],
        )->fetch('assoc') ?: [];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function schedule(int $exam, DateTimeImmutable $now): array
    {
        $rows = $this->db->execute("SELECT o.* FROM exam_occurrences o
            JOIN exam_versions e ON e.id=o.exam_version_id JOIN certifications c ON c.id=e.certification_id
            WHERE o.exam_version_id=? AND o.status='PUBLISHED' AND e.status='PUBLISHED' AND c.status='PUBLISHED'
            ORDER BY o.exam_starts_at, o.code", [$exam])->fetchAll('assoc');

        return ExamSchedule::upcoming(array_values($rows), $now);
    }
}
