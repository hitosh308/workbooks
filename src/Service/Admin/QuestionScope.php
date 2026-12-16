<?php
declare(strict_types=1);

namespace App\Service\Admin;

use Cake\Database\Connection;

/** Verified qualification and optional exam edition carried between administration screens. */
final class QuestionScope
{
    /** Store the verified IDs and labels. */
    private function __construct(
        public readonly int $certification,
        public readonly ?int $exam,
        public readonly string $certificationCode,
        public readonly string $certificationName,
        public readonly ?string $examCode,
        public readonly ?string $examName,
    ) {
    }

    /** Resolve the URL context before displaying it or using it to find candidates. */
    public static function read(Connection $db, mixed $cert, mixed $exam): ?self
    {
        if ($cert === null && $exam === null) {
            return null;
        }
        $certId = ContentChanges::id($cert);
        $examId = $exam === null ? null : ContentChanges::id($exam);
        $row = $db->execute(
            'SELECT c.code,c.name,e.id AS exam_id,e.code AS exam_code,e.name AS exam_name
             FROM certifications c LEFT JOIN exam_versions e ON e.certification_id=c.id AND e.id=? WHERE c.id=?',
            [$examId, $certId],
        )->fetch('assoc');
        if (!$row || ($examId !== null && $row['exam_id'] === null)) {
            throw new AdminDenied('対象資格と試験版の所属を確認してください。', 404);
        }

        return new self($certId, $examId, $row['code'], $row['name'], $row['exam_code'], $row['exam_name']);
    }

    /** @return array{cert:int,exam?:int} */
    public function query(): array
    {
        return ['cert' => $this->certification] + ($this->exam === null ? [] : ['exam' => $this->exam]);
    }
}
