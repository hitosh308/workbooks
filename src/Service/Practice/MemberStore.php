<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Release\ReleaseMode;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Database\Exception\MissingConnectionException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Exception\UnauthorizedException;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Maps the shared practice state to member-owned rows in MySQL.
 *
 * @phpstan-import-type Scope from \App\Service\Practice\PracticeStore
 * @phpstan-import-type HistoryFilter from \App\Service\Practice\PracticeStore
 */
final class MemberStore implements PracticeStore
{
    /**
     * @var array<string,mixed>
     */
    private array $original = [];
    private bool $transaction = false;
    private bool $writing = false;

    /**
     * @param \Cake\Database\Connection $db Connection shared with the publication gate.
     * @param int $member Authenticated account ID.
     * @param string $token Cookie checked again under the write lock.
     * @param \App\Service\Practice\OperationContext $operations Request authorization and UTC deadline.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly int $member,
        private readonly string $token,
        private readonly OperationContext $operations,
    ) {
        ReleaseMode::requireMember();
    }

    /**
     * Read current bookmark receipts in ascending acceptance order inside the open snapshot.
     *
     * @param non-empty-list<string> $hashes Page's bookmark operation fingerprints.
     * @return array<string,string> Fingerprints keyed by operation UUID.
     */
    public function bookmarkOperations(array $hashes): array
    {
        $marks = implode(', ', array_fill(0, count($hashes), 'UNHEX(?)'));
        $rows = $this->db->execute(
            "SELECT operation_uuid, LOWER(HEX(request_hash)) AS fingerprint FROM operation_receipts
             WHERE id IN (
                 SELECT MAX(id) FROM operation_receipts
                 WHERE member_id = ? AND operation_type = 'PREFERENCE' AND request_hash IN ($marks)
                   AND expires_at > UTC_TIMESTAMP(6)
                 GROUP BY request_hash
             ) ORDER BY id",
            [$this->member, ...$hashes],
        )->fetchAll('assoc');

        return array_column($rows, 'fingerprint', 'operation_uuid');
    }

    /**
     * @param bool $create Allow new state.
     * @param bool $expire Guest expiration.
     * @param Scope $scope Member data and lock scope.
     * @return array<string,mixed>
     */
    public function open(bool $create = false, bool $expire = true, array $scope = []): array
    {
        try {
            if ($this->db->inTransaction()) {
                throw new RuntimeException('Member practice requires its own transaction.');
            }
            $snapshot = $scope['snapshot'] ?? false;
            if ($snapshot && $this->db->getDriver() instanceof Mysql) {
                $this->db->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $this->db->begin();
            $this->transaction = true;
            $this->writing = $scope['write'] ?? false;
            $auth = (new MemberSessions($this->db))->authenticate(
                $this->token,
                lock: !$snapshot,
                knownMember: $this->member,
            );
            if ($auth->requireMember() !== $this->member) {
                throw new UnauthorizedException('ログインし直してください。');
            }

            $ids = $scope['ids'] ?? [];
            $data = ['operations' => [], 'shortage_offers' => []];
            $op = $scope['operation'] ?? null;
            if ($this->writing) {
                $this->operations->checkWrite($op, $auth->incarnationUuid);
            }
            if ($op !== null) {
                $record = $this->db->execute(
                    'SELECT HEX(request_hash) AS fingerprint, operation_type, result_reference,
                        expires_at > UTC_TIMESTAMP(6) AS unexpired
                     FROM operation_receipts WHERE member_id = ? AND operation_uuid = ?',
                    [$this->member, $op],
                )->fetch('assoc');
                if ($record && !$record['unexpired']) {
                    $data['expired_operation'] = $op;
                } elseif ($record) {
                    $hash = strtolower($record['fingerprint']);
                    $value = json_decode($record['result_reference'], true, 32, JSON_THROW_ON_ERROR);
                    if ($record['operation_type'] === 'SHORTAGE') {
                        $data['shortage_offers'][$op] = [$hash, $value];
                    } else {
                        if (is_array($value) && isset($value['session_id'], $value['state'])) {
                            $data['operations'][$op] = [$hash, $value['session_id'], $value['state']];
                            $value = $value['session_id'];
                        } else {
                            $data['operations'][$op] = [$hash, $value];
                        }
                        if ($record['operation_type'] === 'PRACTICE' && !in_array($value, $ids, true)) {
                            $ids[] = $value;
                        }
                    }
                }
            }
            if (isset($scope['bookmarkHashes'])) {
                $data['bookmark_base'] = (string)$this->db->execute(
                    "SELECT operation_uuid FROM operation_receipts
                     WHERE member_id = ? AND operation_type = 'PREFERENCE' AND request_hash IN (UNHEX(?), UNHEX(?))
                       AND expires_at > UTC_TIMESTAMP(6)
                     ORDER BY id DESC LIMIT 1",
                    [$this->member, ...$scope['bookmarkHashes']],
                )->fetchColumn(0);
                if ($snapshot) {
                    return $this->original = $data;
                }
            }
            $history = $scope['history'] ?? null;
            if ($history !== null) {
                [$ids, $data['history_page'], $data['history_pages'], $data['history_exams']] =
                    $this->historyPage($history);
            }
            $data['sessions'] = $this->sessions(
                $ids,
                $scope['overview'] ?? false,
                $scope['recentOnly'] ?? false,
                $scope['overviewExam'] ?? null,
            );
            if ($history !== null) {
                $data['sessions'] = array_replace(array_fill_keys($ids, null), $data['sessions']);

                return $this->original = $data;
            }
            if ($op !== null && !$record) {
                foreach ($data['sessions'] as $session) {
                    foreach ($session['answers'] as $position => $answer) {
                        if ($answer['id'] === $op) {
                            $data['operations'][$op] = [hash('sha256', serialize([
                                $session['id'], 'answer', $position, $answer['selected'], $answer['confidence'],
                            ])), $session['id']];
                        }
                    }
                }
            }

            $data['bookmarks'] = [];
            foreach (
                $this->db->execute(
                    'SELECT question_id, UNIX_TIMESTAMP(created) AS marked FROM bookmarks WHERE member_id = ?',
                    [$this->member],
                )->fetchAll('assoc') as $bookmark
            ) {
                $data['bookmarks'][(int)$bookmark['question_id']] = (float)$bookmark['marked'];
            }
            $data['preferences'] = [];
            if ($snapshot) {
                return $this->original = $data;
            }
            foreach (
                $this->db->execute(
                    'SELECT exam_version_id, settings FROM learning_preferences WHERE member_id = ?',
                    [$this->member],
                )->fetchAll('assoc') as $preference
            ) {
                $data['preferences'][(int)$preference['exam_version_id']] = json_decode(
                    $preference['settings'],
                    true,
                    32,
                    JSON_THROW_ON_ERROR,
                );
            }

            return $this->original = $data;
        } catch (PDOException | MissingConnectionException) {
            $this->abort();
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        } catch (Throwable $exception) {
            $this->abort();
            throw $exception;
        }
    }

    /**
     * Fetch only the exam identities needed for the member's dashboard summaries.
     *
     * @param bool $includeStoppedVersions Return activity for still-public qualifications.
     * @return list<array<string,mixed>>
     */
    public function learningExams(bool $includeStoppedVersions = false): array
    {
        $published = $includeStoppedVersions ? '' : " AND e.status = 'PUBLISHED'";
        $rows = $this->db->execute(
            "SELECT e.id AS exam_id, e.code AS exam_code, e.name AS exam,
                    c.id AS certification_id, c.code AS certification_code, c.name AS certification,
                    UNIX_TIMESTAMP(MAX(COALESCE(s.completed_at,
                        CASE WHEN s.modified = s.created THEN s.started_at ELSE s.modified END))) AS last_studied_at
             FROM learning_sessions s
             JOIN exam_versions e ON e.id = s.exam_version_id
             JOIN certifications c ON c.id = e.certification_id
             WHERE s.member_id = ? AND c.status = 'PUBLISHED'$published
             GROUP BY e.id, e.code, e.name, c.id, c.code, c.name
             ORDER BY c.name, e.name, e.id",
            [$this->member],
        )->fetchAll('assoc');

        return array_values($rows);
    }

    /**
     * Load owned exercises in bounded batches inside the dashboard snapshot.
     *
     * @param bool $terminal Select completed and terminated exercises, newest ending first.
     * @return iterable<array<string,array<string,mixed>>>
     */
    public function dashboardSessions(bool $terminal): iterable
    {
        $date = $terminal ? 'COALESCE(s.completed_at, s.started_at)' : 's.started_at';
        $states = $terminal ? "'COMPLETED', 'TERMINATED'" : "'IN_PROGRESS', 'PAUSED'";
        $published = "(e.status = 'PUBLISHED' AND c.status = 'PUBLISHED')";
        if ($terminal) {
            $published = "($published OR EXISTS (SELECT 1 FROM test_results r WHERE r.learning_session_id = s.id))";
        }
        $batchSize = 20;
        $cursor = '';
        $params = [$this->member];
        do {
            $rows = $this->db->execute(
                "SELECT s.id, $date AS exercise_date FROM learning_sessions s
                 JOIN exam_versions e ON e.id = s.exam_version_id
                 JOIN certifications c ON c.id = e.certification_id
                 WHERE s.member_id = ? AND s.status IN ($states) AND $published $cursor
                 ORDER BY exercise_date DESC, s.id DESC LIMIT $batchSize",
                $params,
            )->fetchAll('assoc');
            if (!$rows) {
                break;
            }
            $ids = array_column($rows, 'id');
            yield array_replace(array_fill_keys($ids, []), $this->sessions($ids, false, false, null));
            $last = $rows[array_key_last($rows)];
            $cursor = "AND ($date < ? OR ($date = ? AND s.id < ?))";
            $params = [$this->member, $last['exercise_date'], $last['exercise_date'], $last['id']];
            $loaded = count($rows);
        } while ($loaded === $batchSize);
    }

    /**
     * Read accepted answers only. Drafts and submitted blank slots have no TB29 row.
     *
     * @param int $exam Selected exam version.
     * @param list<int> $questions Currently exercisable question IDs.
     * @return list<array<string,mixed>>
     */
    public function acceptedAnswers(int $exam, array $questions): array
    {
        $answers = [];
        foreach (array_chunk($questions, 500) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $rows = $this->db->execute(
                "SELECT id, question_id, question_version_id AS version_id, is_correct AS correct,
                        answered_at, accepted_sequence AS sequence, invalidated_at IS NULL AS valid
                 FROM answers WHERE member_id = ? AND exam_version_id = ? AND question_id IN ($marks)",
                [$this->member, $exam, ...$batch],
            )->fetchAll('assoc');
            array_push($answers, ...$rows);
        }

        return $answers;
    }

    /**
     * Read the owned answers matching the selected exam/question pairs in batches.
     *
     * @param array<int,list<int>> $questionsByExam Effective question IDs by exam.
     * @return array<int,list<array<string,mixed>>>
     */
    public function acceptedAnswersForExams(array $questionsByExam): array
    {
        $pairs = [];
        foreach ($questionsByExam as $exam => $questions) {
            foreach ($questions as $question) {
                $pairs[] = [$exam, $question];
            }
        }
        $answers = [];
        foreach (array_chunk($pairs, 500) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '(?,?)'));
            $rows = $this->db->execute(
                "SELECT id, exam_version_id, question_id, question_version_id AS version_id, is_correct AS correct,
                        answered_at, accepted_sequence AS sequence, invalidated_at IS NULL AS valid
                 FROM answers WHERE member_id = ? AND (exam_version_id, question_id) IN ($marks)",
                [$this->member, ...array_merge([], ...$batch)],
            )->fetchAll('assoc');
            foreach ($rows as $row) {
                $answers[(int)$row['exam_version_id']][] = $row;
            }
        }

        return $answers;
    }

    /** @inheritDoc */
    public function save(array $data, bool $touch = true): void
    {
        if (!$this->writing || !$this->db->inTransaction()) {
            throw new RuntimeException('Member practice transaction is missing.');
        }
        try {
            $this->persist($data, $touch);
        } catch (PDOException $exception) {
            $cause = $exception->getPrevious();
            $mysqlCode = ($cause instanceof PDOException ? $cause : $exception)->errorInfo[1] ?? null;
            if ($mysqlCode === 1062) {
                throw new ConflictException('同じ操作IDまたは出題枠がすでに確定しています。');
            }
            throw new ServiceUnavailableException('学習データを保存できませんでした。もう一度お試しください。');
        }

        $this->operations->checkDeadline();
        try {
            $committed = $this->db->commit();
        } catch (Throwable) {
            $committed = false;
        }
        if (!$committed) {
            // A failed commit leaves the connection's transaction state uncertain.
            $this->db->getDriver()->disconnect();
            throw new ServiceUnavailableException('学習データの保存を確認できません。もう一度お試しください。');
        }
        $this->transaction = false;
        $this->writing = false;
    }

    /**
     * Import server-owned practice state under the caller's member and guest locks.
     *
     * @param array<string,mixed> $data Guest learning data.
     * @return array{sessions:int,answers:int,bookmarks:int,tests:int}
     */
    public function importGuest(array $data): array
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException('History migration requires a transaction.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $answers = [];
        $tests = 0;
        foreach ($data['sessions'] as $session) {
            $tests += (int)($session['mode'] === Practice::MOCK_TEST);
            $this->saveSession($session, null, $now, insertAnswers: false);
            foreach ($session['answers'] as $position => $answer) {
                $answer['migration_answered_at'] = (new DateTimeImmutable($answer['answered_at']))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
                $answers[] = [$session['id'], $position, $answer, [
                    $answer['migration_answered_at'], $answer['guest_order'] ?? 0, $answer['sequence'],
                ]];
            }
        }
        usort($answers, static fn(array $left, array $right): int => $left[3] <=> $right[3]);
        foreach ($answers as [$id, $position, $answer]) {
            $session = $data['sessions'][$id];
            $slot = $session['slots'][$position];
            $slot['id'] = $this->db->execute(
                'SELECT id FROM learning_session_items WHERE learning_session_id = ? AND position = ?',
                [$session['id'], $position],
            )->fetchColumn(0);
            $this->insertAnswer($session, $slot, $answer, $now);
        }
        $bookmarks = 0;
        foreach ($data['bookmarks'] as $id => $marked) {
            if (
                $this->db->execute(
                    'SELECT 1 FROM bookmarks WHERE member_id = ? AND question_id = ?',
                    [$this->member, $id],
                )->fetchColumn(0) === false
            ) {
                $date = gmdate('Y-m-d H:i:s', (int)$marked);
                $this->db->insert('bookmarks', [
                    'member_id' => $this->member, 'question_id' => $id, 'created' => $date, 'modified' => $date,
                ]);
                $bookmarks++;
            }
        }
        foreach ($data['preferences'] as $exam => $settings) {
            if (
                $this->db->execute(
                    'SELECT 1 FROM learning_preferences WHERE member_id = ? AND exam_version_id = ?',
                    [$this->member, $exam],
                )->fetchColumn(0) === false
            ) {
                $this->db->insert('learning_preferences', [
                    'member_id' => $this->member, 'exam_version_id' => $exam, 'revision' => 1,
                    'settings' => json_encode($settings, JSON_THROW_ON_ERROR), 'created' => $now, 'modified' => $now,
                ]);
            }
        }

        return [
            'sessions' => count($data['sessions']), 'answers' => count($answers),
            'bookmarks' => $bookmarks, 'tests' => $tests,
        ];
    }

    /**
     * @param array<string,mixed> $data Updated practice state.
     * @param bool $touch Record authenticated activity.
     */
    private function persist(array $data, bool $touch): void
    {
        $now = gmdate('Y-m-d H:i:s');
        foreach ($data['sessions'] as $id => $session) {
            $previous = $this->original['sessions'][$id] ?? null;
            if ($previous !== $session) {
                $this->saveSession($session, $previous, $now);
            }
        }

        $this->savePreferences($data, $now);
        foreach ($data['operations'] as $op => $receipt) {
            if (!isset($this->original['operations'][$op])) {
                $type = in_array($receipt[1], ['bookmark', 'preferences'], true) ? 'PREFERENCE' : 'PRACTICE';
                $this->saveReceipt($op, $receipt, $type);
            }
        }
        foreach ($data['shortage_offers'] ?? [] as $op => $receipt) {
            if (($this->original['shortage_offers'][$op] ?? null) !== $receipt) {
                $this->saveReceipt($op, $receipt, 'SHORTAGE');
            }
        }
        if ($touch) {
            (new MemberSessions($this->db))->touch($this->token, $this->member);
        }
    }

    /** @inheritDoc */
    public function abort(): void
    {
        try {
            if ($this->transaction && $this->db->inTransaction()) {
                $this->db->rollback();
            }
        } catch (PDOException | MissingConnectionException) {
            $this->db->getDriver()->disconnect();
            throw new MemberAuthException(MemberAuthStatus::StorageUnavailable);
        } finally {
            $this->original = [];
            $this->transaction = false;
            $this->writing = false;
        }
    }

    /**
     * Read a page of owned session identifiers and owned filter options under the read transaction.
     *
     * @param HistoryFilter $filter Validated filters.
     * @return array{list<string>,int,int,list<array<string,mixed>>}
     */
    private function historyPage(array $filter): array
    {
        $from = ' FROM learning_sessions s
            JOIN exam_versions e ON e.id = s.exam_version_id
            JOIN certifications c ON c.id = e.certification_id
            WHERE s.member_id = ?';
        $exams = $this->db->execute(
            'SELECT DISTINCT c.code AS certification_code, c.name AS certification,
                e.code AS exam_code, e.name AS exam' . $from . ' ORDER BY c.code, e.code',
            [$this->member],
        )->fetchAll('assoc');
        $args = [$this->member];
        foreach (['certification' => 'c.code', 'version' => 'e.code', 'mode' => 's.mode'] as $key => $column) {
            if ($filter[$key] !== '') {
                $from .= ' AND ' . $column . ' = ?';
                $args[] = $filter[$key];
            }
        }
        $pages = max(1, (int)ceil((int)$this->db->execute('SELECT COUNT(*)' . $from, $args)->fetchColumn(0) / 20));
        $page = min($filter['page'], $pages);
        $rows = $this->db->execute(
            'SELECT s.id' . $from . ' ORDER BY s.started_at DESC, s.id DESC LIMIT 20 OFFSET ' . (($page - 1) * 20),
            $args,
        )->fetchAll('assoc');

        return [array_column($rows, 'id'), $page, $pages, array_values($exams)];
    }

    /**
     * @param list<string> $ids Owned exercise UUIDs needed by the operation.
     * @param bool $overview Server-rendered list.
     * @param bool $recentOnly Limit the list to the latest 20 sessions.
     * @param int|null $overviewExam Restrict overview to resumable sessions of this exam.
     * @return array<string,array<string,mixed>>
     */
    private function sessions(array $ids, bool $overview, bool $recentOnly, ?int $overviewExam): array
    {
        if (!$ids && !$overview) {
            return [];
        }

        $sql = 'SELECT s.*, UNIX_TIMESTAMP(s.started_at) AS started, UNIX_TIMESTAMP(s.completed_at) AS ended,
                    e.certification_id, e.code AS exam_code, e.name AS exam_name,
                    c.code AS certification_code, c.name AS certification_name
                FROM learning_sessions s
                JOIN exam_versions e ON e.id = s.exam_version_id
                JOIN certifications c ON c.id = e.certification_id
                WHERE s.member_id = ?';
        $args = [$this->member];
        if ($overview) {
            if ($overviewExam !== null) {
                $sql .= " AND s.exam_version_id = ? AND s.status IN ('IN_PROGRESS', 'PAUSED')";
                $args[] = $overviewExam;
            }
            $sql .= $recentOnly ? ' ORDER BY s.started_at DESC, s.id DESC LIMIT 20'
                : ' ORDER BY s.started_at ASC, s.id ASC';
        } else {
            $sql .= ' AND s.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($args, ...$ids);
        }
        $sessions = [];
        foreach ($this->db->execute($sql, $args)->fetchAll('assoc') as $row) {
            $settings = json_decode($row['settings'], true, 32, JSON_THROW_ON_ERROR);
            $session = [
                'id' => $row['id'], 'exam_id' => (int)$row['exam_version_id'],
                'certification_id' => (int)$row['certification_id'], 'certification_code' => $row['certification_code'],
                'certification' => $row['certification_name'], 'exam_code' => $row['exam_code'],
                'exam' => $row['exam_name'], 'question_code' => $settings['question_code'] ?? null,
                'mode' => $row['mode'], 'reason' => $settings['end_reason'] ?? null,
                'slots' => [], 'answers' => [], 'revision' => (int)$row['revision'],
                'slot_uuids' => $settings['slot_uuids'] ?? [],
                'position' => (int)$row['current_position'], 'screen' => 'question', 'status' => $row['status'],
                'started_at' => (int)$row['started'], 'ended_at' => $row['ended'] === null ? null : (int)$row['ended'],
            ];
            unset($settings['question_code'], $settings['end_reason'], $settings['slot_uuids']);
            $session['settings'] = $settings;
            $sessions[$row['id']] = $session;
        }
        if (!$sessions) {
            return [];
        }
        if ($recentOnly) {
            $sessions = array_reverse($sessions, true);
        }

        $args = array_keys($sessions);
        $marks = implode(',', array_fill(0, count($args), '?'));
        $rows = $this->db->execute(
            "SELECT i.*, v.question_id, v.version_no, a.id AS answer_id, a.selected_choices, a.is_correct, a.confidence,
                    a.answered_at, a.accepted_sequence, a.invalidated_at, v.score_invalidated_at
             FROM learning_session_items i
             JOIN question_versions v ON v.id = i.question_version_id
             JOIN learning_sessions s ON s.id = i.learning_session_id
             LEFT JOIN answers a ON a.learning_session_item_id = i.id AND a.learning_session_id = s.id
                AND a.member_id = s.member_id AND a.exam_version_id = s.exam_version_id
                AND a.question_version_id = i.question_version_id
             WHERE i.learning_session_id IN ($marks) AND s.member_id = ?
             ORDER BY i.learning_session_id, i.position",
            [...$args, $this->member],
        )->fetchAll('assoc');
        foreach ($rows as $row) {
            $session = &$sessions[$row['learning_session_id']];
            $position = (int)$row['position'];
            $excluded = $row['status'] === 'EXCLUDED';
            $slot = [
                'id' => (int)$row['id'], 'inclusion' => (int)$row['exam_question_id'],
                'question' => (int)$row['question_id'], 'version' => (int)$row['question_version_id'],
                'version_no' => (int)$row['version_no'],
                'choices' => json_decode($row['choice_order'], true, 32, JSON_THROW_ON_ERROR), 'excluded' => $excluded,
            ];
            $session['slots'][$position] = $slot;
            if ($row['answer_id'] !== null) {
                $session['answers'][$position] = [
                    'id' => $row['answer_id'], 'exam_id' => $session['exam_id'], 'session_id' => $session['id'],
                    'inclusion_id' => $slot['inclusion'], 'version_id' => $slot['version'],
                    'slot_id' => $slot['id'], 'question_id' => $slot['question'],
                    'certification_id' => $session['certification_id'],
                    'selected' => json_decode($row['selected_choices'], true, 32, JSON_THROW_ON_ERROR),
                    'correct' => (bool)$row['is_correct'], 'confidence' => $row['confidence'],
                    'answered_at' => $row['answered_at'], 'sequence' => $row['accepted_sequence'],
                    'valid' => $row['invalidated_at'] === null,
                    'score_invalidated' => $row['score_invalidated_at'] !== null,
                ];
                if ($session['mode'] !== Practice::MOCK_TEST && $position === $session['position'] && !$excluded) {
                    $session['screen'] = 'explanation';
                }
            }
            unset($session);
        }

        $this->loadTests($sessions);

        return $sessions;
    }

    /**
     * @param array<array<string,mixed>> $sessions Owned sessions keyed by UUID.
     */
    private function loadTests(array &$sessions): void
    {
        $ids = array_keys(array_filter(
            $sessions,
            static fn(array $session): bool => $session['mode'] === Practice::MOCK_TEST,
        ));
        if (!$ids) {
            return;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $drafts = $this->db->execute(
            "SELECT i.learning_session_id, i.position, d.selected_choices, d.confidence
             FROM test_draft_answers d JOIN learning_session_items i ON i.id = d.learning_session_item_id
             WHERE i.learning_session_id IN ($marks)",
            $ids,
        )->fetchAll('assoc');
        foreach ($drafts as $draft) {
            $sessions[$draft['learning_session_id']]['drafts'][(int)$draft['position']] = [
                'selected' => json_decode($draft['selected_choices'], true, 32, JSON_THROW_ON_ERROR),
                'confidence' => $draft['confidence'],
            ];
        }
        $results = $this->db->execute(
            "SELECT r.*, UNIX_TIMESTAMP(r.submitted_at) AS submitted
             FROM test_results r WHERE r.learning_session_id IN ($marks)",
            $ids,
        )->fetchAll('assoc');
        foreach ($results as $result) {
            $sessions[$result['learning_session_id']]['test_result'] = [
                'id' => $result['id'],
                'submitted_at' => (int)$result['submitted'],
                'counts' => self::resultCounts($result),
                'domains' => [],
            ];
        }
        $domains = $this->db->execute(
            "SELECT r.learning_session_id, d.code, x.*
             FROM test_domain_results x JOIN test_results r ON r.id = x.test_result_id
             JOIN exam_domains d ON d.id = x.exam_domain_id
             WHERE r.learning_session_id IN ($marks) ORDER BY d.sort_order, d.id",
            $ids,
        )->fetchAll('assoc');
        foreach ($domains as $domain) {
            $sessions[$domain['learning_session_id']]['test_result']['domains'][(int)$domain['exam_domain_id']] = [
                'code' => $domain['code'], 'counts' => self::resultCounts($domain),
            ];
        }
    }

    /**
     * @param array<string,mixed> $row Database result.
     * @return array<string,int>
     */
    private static function resultCounts(array $row): array
    {
        return array_map('intval', array_intersect_key($row, array_flip([
            'question_count', 'answered_count', 'correct_count', 'unanswered_count', 'excluded_count',
        ])));
    }

    /**
     * @param array<string,mixed> $session Shared state for one exercise.
     * @param array<string,mixed>|null $previous Original owned state.
     * @param string $now Current UTC date-time.
     * @return void
     */
    private function saveSession(array $session, ?array $previous, string $now, bool $insertAnswers = true): void
    {
        $id = $session['id'];
        $settings = $session['settings'] + [
            'question_code' => $session['question_code'], 'end_reason' => $session['reason'],
        ];
        $slotUuids = $session['slot_uuids'] ?? [];
        if (!$insertAnswers) {
            foreach ($session['slots'] as $position => $slot) {
                if (is_string($slot['id'] ?? null)) {
                    $slotUuids[$position] = $slot['id'];
                }
            }
        }
        if ($slotUuids) {
            $settings['slot_uuids'] = $slotUuids;
        }
        $fields = [
            'status' => $session['status'], 'revision' => $session['revision'],
            'current_position' => $session['position'], 'modified' => $now,
            'completed_at' => $session['ended_at'] === null ? null : gmdate('Y-m-d H:i:s', $session['ended_at']),
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
        ];
        if ($previous === null) {
            $this->db->insert('learning_sessions', $fields + [
                'id' => $id, 'member_id' => $this->member, 'exam_version_id' => $session['exam_id'],
                'mode' => $session['mode'], 'started_at' => gmdate('Y-m-d H:i:s', $session['started_at']),
                'created' => $now,
            ]);
        } else {
            $updated = $this->db->update('learning_sessions', $fields, [
                'id' => $id, 'member_id' => $this->member, 'revision' => $previous['revision'],
            ]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('Member practice revision changed during the locked write.');
            }
        }
        foreach ($session['slots'] as $position => $slot) {
            $answer = $session['answers'][$position] ?? null;
            $before = $previous['answers'][$position] ?? null;
            $status = $slot['excluded'] ? 'EXCLUDED' : ($answer ? 'ANSWERED' : 'UNANSWERED');
            if ($previous === null) {
                $this->db->insert('learning_session_items', [
                    'learning_session_id' => $id, 'exam_question_id' => $slot['inclusion'],
                    'question_version_id' => $slot['version'], 'position' => $position,
                    'choice_order' => json_encode($slot['choices'], JSON_THROW_ON_ERROR),
                    'status' => $status, 'created' => $now, 'modified' => $now,
                ]);
            } elseif ($slot['excluded'] !== $previous['slots'][$position]['excluded'] || ($answer && !$before)) {
                $this->db->update('learning_session_items', ['status' => $status, 'modified' => $now], [
                    'id' => $slot['id'], 'learning_session_id' => $id,
                ]);
            }

            if ($insertAnswers && $answer && !$before) {
                $this->insertAnswer($session, $slot, $answer, $now);
            }
        }
        if ($session['mode'] === Practice::MOCK_TEST) {
            $this->saveTest($session, $previous, $now);
        }
    }

    /**
     * Persist drafts and append a submitted result under the member write transaction.
     *
     * @param array<string,mixed> $session Owned exercise.
     * @param array<string,mixed>|null $previous Previous state.
     * @param string $now Current UTC date-time.
     */
    private function saveTest(array $session, ?array $previous, string $now): void
    {
        $oldDrafts = $previous['drafts'] ?? [];
        $drafts = $session['drafts'] ?? [];
        foreach (array_diff_key($oldDrafts, $drafts) as $position => $draft) {
            $this->db->delete('test_draft_answers', ['learning_session_item_id' => $session['slots'][$position]['id']]);
        }
        foreach ($drafts as $position => $draft) {
            if (($oldDrafts[$position] ?? null) === $draft) {
                continue;
            }
            $slot = $previous === null ? $this->db->execute(
                'SELECT id FROM learning_session_items WHERE learning_session_id = ? AND position = ?',
                [$session['id'], $position],
            )->fetchColumn(0) : $session['slots'][$position]['id'];
            $this->db->execute(
                'INSERT INTO test_draft_answers
                    (learning_session_item_id, selected_choices, confidence, created, modified)
                 VALUES (?, ?, ?, ?, ?) AS incoming ON DUPLICATE KEY UPDATE
                 selected_choices = incoming.selected_choices, confidence = incoming.confidence,
                 modified = incoming.modified',
                [$slot, json_encode($draft['selected'], JSON_THROW_ON_ERROR),
                    $draft['confidence'], $now, $now],
            );
        }
        $result = $session['test_result'] ?? null;
        if ($result === null || isset($previous['test_result'])) {
            return;
        }
        $this->db->insert('test_results', $result['counts'] + [
            'id' => $result['id'], 'learning_session_id' => $session['id'],
            'submitted_at' => gmdate('Y-m-d H:i:s', $result['submitted_at']), 'created' => $now,
        ]);
        foreach ($result['domains'] as $domainId => $domain) {
            $this->db->insert('test_domain_results', $domain['counts'] + [
                'test_result_id' => $result['id'], 'exam_domain_id' => $domainId, 'created' => $now,
            ]);
        }
    }

    /**
     * @param array<string,mixed> $session Owned exercise.
     * @param array<string,mixed> $slot Fixed exercise item.
     * @param array<string,mixed> $answer Server-graded answer.
     * @param string $now Current UTC date-time.
     */
    private function insertAnswer(array $session, array $slot, array $answer, string $now): void
    {
        // The member lock preserves relative order; MySQL allocates the global sequence.
        $this->db->insert('answers', [
            'id' => $answer['id'], 'learning_session_item_id' => $slot['id'],
            'member_id' => $this->member, 'learning_session_id' => $session['id'],
            'exam_version_id' => $session['exam_id'],
            'question_id' => $slot['question'], 'question_version_id' => $slot['version'],
            'selected_choices' => json_encode($answer['selected'], JSON_THROW_ON_ERROR),
            'is_correct' => (int)$answer['correct'], 'confidence' => $answer['confidence'],
            'answered_at' => $answer['migration_answered_at']
                ?? ($session['mode'] === Practice::MOCK_TEST
                    ? gmdate('Y-m-d H:i:s', $session['test_result']['submitted_at']) : $now),
            'created' => $now,
            'invalidated_at' => $answer['valid'] ? null : $now,
        ]);
    }

    /**
     * @param array<string,mixed> $data Updated practice state.
     * @param string $now Current UTC date-time.
     */
    private function savePreferences(array $data, string $now): void
    {
        foreach (array_diff_key($this->original['bookmarks'], $data['bookmarks']) as $id => $time) {
            $this->db->delete('bookmarks', ['member_id' => $this->member, 'question_id' => $id]);
        }
        foreach (array_diff_key($data['bookmarks'], $this->original['bookmarks']) as $id => $time) {
            $this->db->insert('bookmarks', [
                'member_id' => $this->member, 'question_id' => $id, 'created' => $now, 'modified' => $now,
            ]);
        }
        foreach ($data['preferences'] as $exam => $settings) {
            if (($this->original['preferences'][$exam] ?? null) === $settings) {
                continue;
            }
            $this->db->execute(
                'INSERT INTO learning_preferences (member_id,exam_version_id,settings,revision,created,modified)
                 VALUES (?,?,?,1,?,?) AS incoming
                 ON DUPLICATE KEY UPDATE settings=incoming.settings,
                     revision=learning_preferences.revision+1, modified=incoming.modified',
                [$this->member, $exam, json_encode($settings, JSON_THROW_ON_ERROR), $now, $now],
            );
        }
    }

    /**
     * @param string $op Idempotency UUID.
     * @param array{0:string,1:string|int,2?:array<string,mixed>} $receipt Fingerprint and result.
     * @param string $type Operation class.
     */
    private function saveReceipt(string $op, array $receipt, string $type): void
    {
        $reference = isset($receipt[2]) ? ['session_id' => $receipt[1], 'state' => $receipt[2]] : $receipt[1];
        $result = json_encode($reference, JSON_THROW_ON_ERROR);
        if (isset($this->original['shortage_offers'][$op])) {
            $this->db->execute(
                "UPDATE operation_receipts SET operation_type = ?, result_reference = ?, modified = UTC_TIMESTAMP(6)
                 WHERE member_id = ? AND operation_uuid = ? AND operation_type = 'SHORTAGE'",
                [$type, $result, $this->member, $op],
            );

            return;
        }
        $this->db->execute(
            'INSERT INTO operation_receipts
             (operation_uuid,member_id,operation_type,request_hash,result_reference,expires_at,created,modified)
             VALUES (?,?,?,UNHEX(?),?,UTC_TIMESTAMP(6) + INTERVAL 30 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
            [$op, $this->member, $type, $receipt[0], $result],
        );
    }
}
