<?php
declare(strict_types=1);

namespace App\Poc04;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;

final class Learning
{
    private const SCOPES = [
        'qualification' => ['qualifications', 'id=?', ['qualification_id']],
        'exam' => ['exams', 'qualification_id=? AND exam_id=?', ['qualification_id', 'exam_id']],
        'problem' => ['problems', 'qualification_id=? AND problem_id=?', ['qualification_id', 'problem_id']],
        'version' => [
            'versions',
            'qualification_id=? AND problem_id=? AND version_no=?',
            ['qualification_id', 'problem_id', 'version_no'],
        ],
        'offering' => [
            'offerings',
            'qualification_id=? AND exam_id=? AND problem_id=? AND version_no=?',
            ['qualification_id', 'exam_id', 'problem_id', 'version_no'],
        ],
    ];

    /**
     * Use the injected checkpoint only for deterministic integration tests.
     */
    public function __construct(private Store $db, private ?Closure $checkpoint = null)
    {
    }

    /**
     * Pin the current eligible offerings under the publication locks.
     */
    public function start(int $member, int $qualification, int $exam, string $mode): int
    {
        if (!in_array($mode, ['practice', 'test'], true)) {
            throw new Rejected('invalid_mode');
        }

        return $this->db->transaction(function () use ($member, $qualification, $exam, $mode): int {
            $this->authorize($member);
            $scope = ['qualification_id' => $qualification, 'exam_id' => $exam];
            if (!$this->examOpen($scope)) {
                throw new Rejected('ended');
            }
            $offerings = $this->db->rows(
                'SELECT * FROM offerings WHERE qualification_id=? AND exam_id=? AND current_version=1'
                . ' ORDER BY problem_id, version_no',
                [$qualification, $exam],
            );
            $offerings = $this->eligible($offerings);
            if ($offerings === []) {
                throw new Rejected('ended');
            }
            $this->db->query(
                'INSERT INTO learning_sessions (member_id,qualification_id,exam_id,mode) VALUES (?,?,?,?)',
                [$member, $qualification, $exam, $mode],
            );
            $id = $this->db->insertedId();
            foreach (array_values($offerings) as $index => $offering) {
                $this->db->query(
                    'INSERT INTO slots VALUES (?,?,?,?,?,?)',
                    [$id, $index + 1, $qualification, $exam, $offering['problem_id'], $offering['version_no']],
                );
            }

            return $id;
        });
    }

    /**
     * Return the current revision, visible slots, and the grade adjusted for stops.
     *
     * @return array<string, mixed>
     */
    public function state(int $member, int $id): array
    {
        return $this->db->transaction(function () use ($member, $id): array {
            $this->authorize($member);
            $session = $this->session($member, $id, 'FOR SHARE');
            $eligible = $this->sessionSlots($session);
            $grade = null;
            if ($session['state'] === 'submitted') {
                $total = count($eligible);
                $correct = 0;
                foreach ($this->db->rows('SELECT slot_no, correct FROM answers WHERE session_id=?', [$id]) as $answer) {
                    if (isset($eligible[$answer['slot_no']])) {
                        $correct += (int)$answer['correct'];
                    }
                }
                $grade = [
                    'effective' => $total,
                    'correct' => $correct,
                    'rate' => $total === 0 ? null : $correct / $total,
                ];
            }

            return [
                'revision' => $session['revision'],
                'state' => $eligible === [] ? 'ended' : $session['state'],
                'slots' => array_map(
                    static fn(array $slot): array => array_intersect_key(
                        $slot,
                        array_flip(['slot_no', 'problem_id', 'version_no', 'body']),
                    ),
                    array_values($eligible),
                ),
                'drafts' => $session['state'] === 'open' ? array_values(array_filter(
                    $this->db->rows('SELECT slot_no,choice FROM drafts WHERE session_id=? ORDER BY slot_no', [$id]),
                    static fn(array $draft): bool => isset($eligible[$draft['slot_no']]),
                )) : [],
                'grade' => $grade,
            ];
        });
    }

    /**
     * Retain the original grade and expose current eligibility separately.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $member, int $id): array
    {
        return $this->db->transaction(function () use ($member, $id): array {
            $this->authorize($member);
            $session = $this->session($member, $id, 'FOR SHARE');
            $eligible = $this->sessionSlots($session);
            $answers = $this->db->rows(
                'SELECT * FROM answers WHERE session_id=? ORDER BY revision, slot_no, id',
                [$id],
            );
            foreach ($answers as &$answer) {
                $slot = $eligible[$answer['slot_no']] ?? null;
                $answer['valid'] = $slot !== null;
                $answer['body'] = $slot['body'] ?? null;
                $answer['answered_at_jst'] = (new DateTimeImmutable($answer['answered_at'], new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d\TH:i:s.uP');
            }

            return $answers;
        });
    }

    /**
     * Return only currently eligible answers for review.
     *
     * @return list<array<string, mixed>>
     */
    public function review(int $member, int $id): array
    {
        return array_values(array_filter(
            $this->history($member, $id),
            static fn(array $answer): bool => $answer['valid'],
        ));
    }

    /**
     * Finalize one slot and keep the member-supplied answer UUID.
     *
     * @return array<string, mixed>
     */
    public function answer(
        int $member,
        string $op,
        int $id,
        int $revision,
        int $slot,
        string $answerId,
        int $choice,
    ): array {
        $answerId = $this->uuid($answerId);
        $this->choice($choice);

        return $this->mutateSession(
            $member,
            $op,
            'answer',
            $id,
            [$revision, $slot, $answerId, $choice],
            function (array $session) use ($id, $revision, $slot, $answerId, $choice): array {
                $this->requireOpen($session, 'practice');
                $question = $this->activeSlot($session, $slot);
                if ($this->db->row('SELECT id FROM answers WHERE session_id=? AND slot_no=?', [$id, $slot])) {
                    throw new Rejected('already_answered');
                }
                $this->advance($session, $revision);
                try {
                    $this->saveAnswer($session, $question, $answerId, $choice);
                } catch (PDOException $failure) {
                    // The session lock and slot check rule out a competing insert for this slot.
                    if (($failure->errorInfo[1] ?? null) === 1062) {
                        throw new Rejected('answer_id_used', previous: $failure);
                    }

                    throw $failure;
                }
                $this->notify('answer_saved');

                return ['answer_id' => $answerId, 'revision' => $revision + 1];
            },
        );
    }

    /**
     * Save a test draft while the test is open and the slot is eligible.
     *
     * @return array<string, mixed>
     */
    public function draft(int $member, string $op, int $id, int $revision, int $slot, int $choice): array
    {
        $this->choice($choice);

        return $this->mutateSession(
            $member,
            $op,
            'draft',
            $id,
            [$revision, $slot, $choice],
            function (array $session) use ($id, $revision, $slot, $choice): array {
                $this->requireOpen($session, 'test');
                $this->activeSlot($session, $slot);
                $this->advance($session, $revision);
                $this->db->query(
                    'INSERT INTO drafts VALUES (?,?,?) AS incoming ON DUPLICATE KEY UPDATE choice=incoming.choice',
                    [$id, $slot, $choice],
                );

                return ['revision' => $revision + 1];
            },
        );
    }

    /**
     * Finalize eligible drafts and store the original grade in one transaction.
     *
     * @return array<string, mixed>
     */
    public function submit(int $member, string $op, int $id, int $revision): array
    {
        return $this->mutateSession($member, $op, 'submit', $id, [$revision], function (array $session) use (
            $id,
            $revision,
        ): array {
            if ($session['state'] === 'submitted') {
                return ['grade_session_id' => $id, 'revision' => $session['revision']];
            }
            $this->requireOpen($session, 'test');
            $eligible = $this->sessionSlots($session);
            if ($eligible === []) {
                throw new Rejected('ended');
            }
            $this->advance($session, $revision, 'submitted');
            $correct = 0;
            foreach ($this->db->rows('SELECT * FROM drafts WHERE session_id=? ORDER BY slot_no', [$id]) as $draft) {
                $slot = $eligible[$draft['slot_no']] ?? null;
                if ($slot !== null) {
                    $correct += (int)$this->saveAnswer($session, $slot, $this->newUuid(), $draft['choice']);
                    $this->notify('test_answer_saved');
                }
            }
            $this->db->query('INSERT INTO grades VALUES (?,?,?)', [$id, count($eligible), $correct]);

            return ['grade_session_id' => $id, 'revision' => $revision + 1];
        });
    }

    /**
     * Apply the requested bookmark state against the member sync sequence.
     *
     * @return array<string, mixed>
     */
    public function bookmark(int $member, string $op, int $sequence, int $qualification, int $problem, bool $add): array
    {
        return $this->sync(
            $member,
            $op,
            'bookmark',
            $problem,
            $sequence,
            [$qualification, $add],
            function () use ($member, $qualification, $problem, $add): void {
                $this->scope('problem', ['qualification_id' => $qualification, 'problem_id' => $problem]);
                if ($add) {
                    $this->db->query(
                        'INSERT INTO bookmarks VALUES (?,?,?) ON DUPLICATE KEY UPDATE member_id=bookmarks.member_id',
                        [$member, $qualification, $problem],
                    );
                } else {
                    $this->db->query(
                        'DELETE FROM bookmarks WHERE member_id=? AND qualification_id=? AND problem_id=?',
                        [$member, $qualification, $problem],
                    );
                }
            },
        );
    }

    /**
     * Save the question count against the member sync sequence.
     *
     * @return array<string, mixed>
     */
    public function settings(int $member, string $op, int $sequence, int $count): array
    {
        if ($count < 1 || $count > 100) {
            throw new Rejected('invalid_count');
        }

        return $this->sync(
            $member,
            $op,
            'settings',
            $member,
            $sequence,
            [$count],
            function () use ($member, $count): void {
                $this->db->query('UPDATE preferences SET question_count=? WHERE member_id=?', [$count, $member]);
            },
        );
    }

    /**
     * Read the sync sequence and its corresponding settings and bookmarks.
     *
     * @return array<string, mixed>
     */
    public function syncState(int $member): array
    {
        return $this->db->transaction(function () use ($member): array {
            $this->authorize($member);
            $preferences = $this->db->row('SELECT * FROM preferences WHERE member_id=? FOR SHARE', [$member])
                ?? throw new Rejected('not_found');

            return [
                'sequence' => $preferences['sequence_no'],
                'question_count' => $preferences['question_count'],
                'bookmarks' => $this->db->rows(
                    'SELECT qualification_id,problem_id FROM bookmarks WHERE member_id=? ORDER BY 1,2',
                    [$member],
                ),
            ];
        });
    }

    /**
     * Apply an irreversible stop. The caller is the trusted PoC administrative harness.
     *
     * @param list<int> $ids
     */
    public function stop(string $scope, array $ids): void
    {
        [$table, $where, $columns] = self::SCOPES[$scope] ?? throw new Rejected('invalid_scope');
        if (count($ids) !== count($columns)) {
            throw new Rejected('invalid_scope');
        }
        $this->db->transaction(function () use ($table, $where, $ids): void {
            $row = $this->db->row("SELECT stopped FROM $table WHERE $where FOR UPDATE", $ids);
            if ($row === null) {
                throw new Rejected('not_found');
            }
            $this->db->query("UPDATE $table SET stopped=1 WHERE $where", $ids);
            $this->notify('scope_stopped');
        });
    }

    /**
     * Switch the current offering while keeping the previous slots readable.
     */
    public function publish(int $qualification, int $exam, int $problem, int $version): void
    {
        $this->db->transaction(function () use ($qualification, $exam, $problem, $version): void {
            $key = [
                'qualification_id' => $qualification,
                'exam_id' => $exam,
                'problem_id' => $problem,
                'version_no' => $version,
            ];
            if (
                $this->scope('qualification', $key)['stopped']
                || $this->scope('exam', $key, 'FOR UPDATE')['stopped']
                || $this->scope('problem', $key)['stopped']
                || $this->scope('version', $key)['stopped']
            ) {
                throw new Rejected('ended');
            }
            $this->db->query(
                'UPDATE offerings SET current_version=0 WHERE qualification_id=? AND exam_id=? AND active_problem=?',
                [$qualification, $exam, $problem],
            );
            $this->db->query(
                'INSERT INTO offerings (qualification_id,exam_id,problem_id,version_no) VALUES (?,?,?,?)'
                . ' ON DUPLICATE KEY UPDATE current_version=IF(stopped,0,1)',
                [$qualification, $exam, $problem, $version],
            );
            if ($this->scope('offering', $key)['stopped']) {
                throw new Rejected('ended');
            }
        });
    }

    /**
     * Check current access and lock the session before claiming an operation UUID.
     *
     * @param list<mixed> $fields
     * @return array<string, mixed>
     */
    private function mutateSession(
        int $member,
        string $op,
        string $kind,
        int $id,
        array $fields,
        Closure $write,
    ): array {
        return $this->db->transaction(function () use ($member, $op, $kind, $id, $fields, $write): array {
            $this->authorize($member);
            $session = $this->session($member, $id, 'FOR UPDATE');

            return $this->receipt($member, $op, $kind, $id, $fields, fn(): array => $write($session));
        });
    }

    /**
     * Serialize settings and bookmark writes against a shared member sequence.
     *
     * @param list<mixed> $fields
     * @return array<string, mixed>
     */
    private function sync(
        int $member,
        string $op,
        string $kind,
        int $target,
        int $sequence,
        array $fields,
        Closure $write,
    ): array {
        return $this->db->transaction(function () use (
            $member,
            $op,
            $kind,
            $target,
            $sequence,
            $fields,
            $write,
        ): array {
            $this->authorize($member);
            $preferences = $this->db->row('SELECT * FROM preferences WHERE member_id=? FOR UPDATE', [$member])
                ?? throw new Rejected('not_found');

            return $this->receipt(
                $member,
                $op,
                $kind,
                $target,
                [$sequence, ...$fields],
                function () use ($member, $sequence, $preferences, $write): array {
                    if ($preferences['sequence_no'] !== $sequence) {
                        throw new Rejected('stale_sequence');
                    }
                    $write();
                    $this->db->query('UPDATE preferences SET sequence_no=sequence_no+1 WHERE member_id=?', [$member]);

                    return ['sequence' => $sequence + 1];
                },
            );
        });
    }

    /**
     * Claim the member UUID or return its committed result before comparing revision.
     *
     * @param list<mixed> $fields
     * @return array<string, mixed>
     */
    private function receipt(int $member, string $op, string $kind, int $target, array $fields, Closure $write): array
    {
        $op = $this->uuid($op);
        $hash = hash('sha256', json_encode([1, $kind, $target, ...$fields], JSON_THROW_ON_ERROR), true);
        $key = [$member, $op];
        $this->db->query(
            'INSERT INTO operations (member_id,operation_id,kind,target_id,request_hash) VALUES (?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE operation_id=operations.operation_id',
            [...$key, $kind, $target, $hash],
        );
        $record = $this->db->row('SELECT * FROM operations WHERE member_id=? AND operation_id=? FOR UPDATE', $key)
            ?? throw new Rejected('not_found');
        if (!hash_equals($record['request_hash'], $hash)) {
            throw new Rejected('operation_id_conflict');
        }
        if ($record['result'] !== null) {
            return json_decode($record['result'], true, flags: JSON_THROW_ON_ERROR);
        }
        $result = $write();
        $this->db->query(
            'UPDATE operations SET result=?, processed_at=CURRENT_TIMESTAMP(6) WHERE member_id=? AND operation_id=?',
            [json_encode($result, JSON_THROW_ON_ERROR), ...$key],
        );
        $this->notify('receipt_saved');

        return $result;
    }

    /**
     * Hold member activity stable through commit or rollback.
     */
    private function authorize(int $member): void
    {
        $row = $this->db->row('SELECT active FROM members WHERE id=? FOR SHARE', [$member]);
        if (!$row || !$row['active']) {
            throw new Rejected('unauthorized');
        }
    }

    /**
     * Find the member-owned session without exposing another member’s session.
     *
     * @return array<string, mixed>
     */
    private function session(int $member, int $id, string $lock): array
    {
        $session = $this->db->row("SELECT * FROM learning_sessions WHERE id=? AND member_id=? $lock", [$id, $member]);

        return $session ?? throw new Rejected('not_found');
    }

    /**
     * Compare and increment the revision in the same update.
     *
     * @param array<string, mixed> $session
     */
    private function advance(array $session, int $revision, string $state = 'open'): void
    {
        $update = $this->db->query(
            'UPDATE learning_sessions SET revision=revision+1,state=? WHERE id=? AND member_id=? AND revision=?',
            [$state, $session['id'], $session['member_id'], $revision],
        );
        if ($update->rowCount() !== 1) {
            throw new Rejected('stale_revision');
        }
    }

    /**
     * Require the expected session mode and a writable state.
     *
     * @param array<string, mixed> $session
     */
    private function requireOpen(array $session, string $mode): void
    {
        if ($session['mode'] !== $mode || $session['state'] !== 'open') {
            throw new Rejected('invalid_state');
        }
    }

    /**
     * Resolve the session’s pinned slots against the current stop state.
     *
     * @param array<string, mixed> $session
     * @return array<int, array<string, mixed>>
     */
    private function sessionSlots(array $session): array
    {
        if (!$this->examOpen($session)) {
            return [];
        }
        $slots = $this->db->rows(
            'SELECT * FROM slots WHERE session_id=? ORDER BY problem_id,version_no,slot_no',
            [$session['id']],
        );

        return $this->eligible($slots);
    }

    /**
     * Lock the relevant stop scopes through commit for one slot.
     *
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function activeSlot(array $session, int $slot): array
    {
        if (!$this->examOpen($session)) {
            throw new Rejected('ended');
        }
        $row = $this->db->row('SELECT * FROM slots WHERE session_id=? AND slot_no=?', [$session['id'], $slot]);

        return $row === null
            ? throw new Rejected('excluded_slot')
            : ($this->eligible([$row])[$slot] ?? throw new Rejected('excluded_slot'));
    }

    /**
     * Check stop status from the qualification down to the exam.
     *
     * @param array<string, mixed> $key
     */
    private function examOpen(array $key): bool
    {
        return !$this->scope('qualification', $key)['stopped'] && !$this->scope('exam', $key)['stopped'];
    }

    /**
     * Lock lower-level scopes in the order of the supplied slots.
     *
     * @param array<int, array<string, mixed>> $slots
     * @return array<int, array<string, mixed>>
     */
    private function eligible(array $slots): array
    {
        $eligible = [];
        foreach ($slots as $index => $slot) {
            if ($this->scope('problem', $slot)['stopped']) {
                continue;
            }
            $version = $this->scope('version', $slot);
            if ($version['stopped'] || $this->scope('offering', $slot)['stopped']) {
                continue;
            }
            $eligible[$slot['slot_no'] ?? $index] = $slot + [
                'correct_choice' => $version['correct_choice'],
                'body' => $version['body'],
            ];
        }

        return $eligible;
    }

    /**
     * Read a publication scope with a lock using its complete primary key.
     *
     * @param array<string, mixed> $key
     * @return array<string, mixed>
     */
    private function scope(string $scope, array $key, string $lock = 'FOR SHARE'): array
    {
        [$table, $where, $columns] = self::SCOPES[$scope];
        $params = array_map(static fn(string $column): int => $key[$column], $columns);

        return $this->db->row("SELECT * FROM $table WHERE $where $lock", $params) ?? throw new Rejected('not_found');
    }

    /**
     * Record the pinned version and immutable original scoring decision.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $slot
     */
    private function saveAnswer(array $session, array $slot, string $answerId, int $choice): bool
    {
        $correct = $slot['correct_choice'] === $choice;
        $this->db->query(
            'INSERT INTO answers (answer_id,session_id,member_id,slot_no,qualification_id,exam_id,problem_id,'
            . 'version_no,choice,correct,revision) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [
                $answerId, $session['id'], $session['member_id'], $slot['slot_no'], $slot['qualification_id'],
                $slot['exam_id'], $slot['problem_id'], $slot['version_no'], $choice, (int)$correct,
                $session['revision'] + 1,
            ],
        );

        return $correct;
    }

    /**
     * Validate and normalize UUIDs before hashing or comparing them.
     */
    private function uuid(string $id): string
    {
        $id = strtolower($id);
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $id)) {
            throw new Rejected('invalid_uuid');
        }

        return $id;
    }

    /**
     * Generate the server-side UUID for a finalized test draft.
     */
    private function newUuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    /**
     * Validate the PoC four-choice answer format.
     */
    private function choice(int $choice): void
    {
        if ($choice < 1 || $choice > 4) {
            throw new Rejected('invalid_choice');
        }
    }

    /**
     * Pause or inject a failure at a known transaction boundary in tests.
     */
    private function notify(string $event): void
    {
        if ($this->checkpoint !== null) {
            ($this->checkpoint)($event);
        }
    }
}
