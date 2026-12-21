<?php
declare(strict_types=1);

namespace App\Service\Practice;

use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\NotFoundException;
use Cake\Utility\Text;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** @phpstan-import-type Projection from \App\Service\Practice\EffectiveAnswers */
final class Practice
{
    public const MOCK_TEST = 'MOCK_TEST';
    public const BOOKMARK_REVIEW = 'REVIEW_BOOKMARK';
    public const INCORRECT_REVIEW = 'REVIEW_INCORRECT';
    public const UNANSWERED_REVIEW = 'REVIEW_UNANSWERED';
    public const REVIEW_MODES = [
        self::INCORRECT_REVIEW => '不正解問題の復習',
        self::UNANSWERED_REVIEW => '未回答問題の演習',
        self::BOOKMARK_REVIEW => 'ブックマーク復習',
    ];
    public const MODE_LABELS = [
        'PRACTICE' => '通常・クイック演習', 'SINGLE_QUESTION' => '個別問題',
        ...self::REVIEW_MODES, self::MOCK_TEST => '実力テスト',
    ];
    /**
     * @var list<string> Events from a newly committed operation in this request.
     */
    public array $analyticsEvents = [];

    private const REVIEW_KEYS = [
        self::INCORRECT_REVIEW => 'incorrect',
        self::UNANSWERED_REVIEW => 'unanswered',
        self::BOOKMARK_REVIEW => 'bookmarked',
    ];

    /**
     * Connect learner persistence and the publication catalog.
     *
     * @param \App\Service\Practice\PracticeStore $store Store.
     * @param \App\Service\Practice\PracticeCatalog $catalog Catalog.
     */
    public function __construct(private PracticeStore $store, public readonly PracticeCatalog $catalog)
    {
    }

    /**
     * Validate an operation or session UUID.
     *
     * @param mixed $value Untrusted parameter.
     * @return string
     */
    public static function uuid(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value)) {
            throw new BadRequestException('操作識別子が無効です。');
        }

        return strtolower($value);
    }

    /**
     * Validate a public catalog code.
     *
     * @param mixed $value Untrusted parameter.
     * @return string
     */
    public static function code(mixed $value): string
    {
        if (!is_string($value) || $value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 64) {
            throw new BadRequestException('コードが無効です。');
        }

        return $value;
    }

    /**
     * Read a positive integer from SSR or JSON.
     *
     * @param mixed $value Untrusted parameter.
     * @return int
     */
    public static function number(mixed $value): int
    {
        if (
            (!is_string($value) && !is_int($value)) || filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            ) === false
        ) {
            throw new BadRequestException('数値が無効です。');
        }

        return (int)$value;
    }

    /**
     * Validate and normalize the reusable exercise conditions.
     *
     * @param array<string, mixed> $input Submitted operation fields.
     * @return array<string, mixed>
     */
    public static function settings(array $input): array
    {
        $domains = $input['domain_codes'] ?? [];
        $count = self::number($input['question_count'] ?? 10);
        $order = $input['order'] ?? 'RANDOM';
        $shuffle = $input['shuffle_choices'] ?? true;
        if (
            !is_array($domains) || !array_is_list($domains) || count($domains) > 500
            || !in_array($count, [1, 5, 10, 20, 50], true)
            || !in_array($order, ['RANDOM', 'REGISTERED'], true)
            || !in_array($shuffle, [true, false, '1', '0'], true)
        ) {
            throw new BadRequestException('演習設定が無効です。');
        }
        $domains = array_map(self::code(...), $domains);
        sort($domains);
        if (count(array_unique($domains)) !== count($domains)) {
            throw new BadRequestException('分野が重複しています。');
        }

        return ['domain_codes' => $domains, 'question_count' => $count, 'order' => $order,
            'shuffle_choices' => $shuffle === true || $shuffle === '1'];
    }

    /**
     * Start a new exercise or replay the existing start receipt.
     *
     * @param array<string, mixed> $input Submitted operation fields.
     * @param bool $standardOnly Require the current standard version for a new SSR session.
     * @return array<string, mixed>
     */
    public function start(array $input, bool $standardOnly = false): array
    {
        $this->analyticsEvents = [];
        $idempotency = self::uuid($input['operation_id'] ?? null);
        $cert = self::code($input['certification_code'] ?? null);
        $exam = self::code($input['exam_version_code'] ?? null);
        $settings = self::settings($input);
        $mode = $input['mode'] ?? null;
        $review = is_string($mode) && isset(self::REVIEW_MODES[$mode]);
        $mock = $mode === self::MOCK_TEST;
        if (
            (!$review && !in_array($mode, ['PRACTICE', 'SINGLE_QUESTION', self::MOCK_TEST], true))
            || ($settings['question_count'] === 1) !== ($mode === 'SINGLE_QUESTION')
            || ($mode === 'SINGLE_QUESTION' && $settings['domain_codes'])
            || (($review || $mock) && ($settings['order'] !== 'RANDOM' || $settings['domain_codes']))
            || ($review && isset($input['question_code']))
            || ($mock && (!in_array($settings['question_count'], [10, 20, 50], true)
                || !$settings['shuffle_choices'] || isset($input['question_code'])))
        ) {
            throw new BadRequestException('演習モードが無効です。');
        }
        $quick = ($input['quick'] ?? null) === '1';
        $question = $mode === 'SINGLE_QUESTION' ? self::code($input['question_code'] ?? null) : null;
        $repeat = isset($input['repeat_from']) ? self::uuid($input['repeat_from']) : null;
        $exclude = isset($input['exclude_from']) ? self::uuid($input['exclude_from']) : null;
        if (($repeat !== null && $exclude !== null) || ($mock && ($repeat !== null || $exclude !== null || $quick))) {
            throw new BadRequestException('再演習の方法が無効です。');
        }
        $fingerprint = $this->fingerprint([
            'start', $cert, $exam, $settings, $mode, $question, $quick, $repeat, $exclude,
        ]);
        $data = $this->store->open(true, scope: [
            'ids' => array_values(array_filter([$repeat, $exclude])),
            'operation' => $idempotency, 'write' => true,
        ]);
        if ($data === null) {
            throw new NotFoundException('ゲスト学習データが見つかりません。');
        }
        try {
            $examRow = $standardOnly ? null : $this->catalog->exam($cert, $exam);
            $previous = $this->receipt($data, $idempotency, $fingerprint, strict: $mock || $review);
            if ($previous !== null) {
                if ($standardOnly) {
                    $this->catalog->exam($cert, $exam);
                }

                return $this->withPublicationLock(function () use ($data, $previous): array {
                    $stored = $this->owned($data, $previous);
                    if (isset($stored['test_result'])) {
                        return ['session' => $stored];
                    }
                    [$session, $changed] = $this->current($stored);
                    if ($changed) {
                        $data['sessions'][$previous] = $session;
                        $this->store->save($data, false);
                    }

                    return ['session' => $session];
                });
            }

            return $this->withPublicationLock(function () use (
                $review,
                $mock,
                $repeat,
                $exclude,
                $input,
                $examRow,
                $settings,
                $mode,
                $cert,
                $exam,
                $data,
                $idempotency,
                $fingerprint,
                $question,
                $quick,
            ): array {
                $examRow ??= $this->catalog->requireStandardExam($cert, $exam);
                if ($mock && !(bool)$examRow['test_enabled']) {
                    throw new ConflictException('この試験版では実力テストを開始できません。');
                }
                $examId = (int)$examRow['id'];
                $eligible = $review
                    ? $this->reviewCandidates($examId, $data, true)[self::REVIEW_KEYS[$mode]]
                    : $this->catalog->candidates($examId, $settings['domain_codes'], $question);
                if ($repeat !== null || $exclude !== null) {
                    $finished = $this->owned($data, $repeat ?? $exclude);
                    if (!Progress::terminal($finished['status']) || $finished['exam_id'] !== (int)$examRow['id']) {
                        throw new BadRequestException('再演習の対象が無効です。');
                    }
                    $previousQuestions = array_column($finished['slots'], 'question');
                    $eligible = array_column($eligible, null, 'question');
                    if ($repeat !== null) {
                        $stableOrder = [];
                        foreach ($previousQuestions as $questionId) {
                            if (isset($eligible[$questionId])) {
                                $stableOrder[] = $eligible[$questionId];
                            }
                        }
                        $eligible = $stableOrder;
                    } else {
                        $eligible = array_diff_key($eligible, array_flip($previousQuestions));
                    }
                    $eligible = array_values($eligible);
                }
                if (!$eligible && ($review || $mock)) {
                    return ['available' => 0];
                }
                if (!$eligible) {
                    throw new ConflictException('出題可能な問題がありません。');
                }
                $requested = $settings['question_count'];
                $random = $settings['order'] === 'RANDOM' && ($repeat === null || $review);
                if (!$review && $question === null && !$settings['domain_codes']) {
                    $eligible = PracticeSelection::select($eligible, $requested, $random);
                } elseif ($random) {
                    shuffle($eligible);
                }
                $available = count($eligible);
                if ($available === 0) {
                    return ['available' => 0];
                }
                $confirmed = isset($input['confirmed_count']) ? self::number($input['confirmed_count']) : null;
                if ($available < $requested) {
                    $offer = $data['shortage_offers'][$idempotency] ?? null;
                    $accepted = $offer === [$fingerprint, $available]
                        && ($confirmed === $available || ($input['accept_adjusted_count'] ?? false) === true);
                    if (!$accepted) {
                        $data['shortage_offers'][$idempotency] = [$fingerprint, $available];
                        $this->store->save($data, false);

                        return ['available' => $available];
                    }
                }
                if ($mode === self::MOCK_TEST) {
                    $this->catalog->requireMockEnabled((int)$examRow['id']);
                }
                $selected = array_slice($eligible, 0, $requested);
                if ($settings['domain_codes']) {
                    $selected = PracticeSelection::orderSelected($selected);
                }
                $slots = [];
                foreach ($selected as $candidate) {
                    if (!$review) {
                        if (!$this->eligible($examId, $candidate, true, starting: true)) {
                            throw new ConflictException('出題可能な問題が変更されました。もう一度確認してください。');
                        }
                        $this->catalog->explanations->requireReady($candidate['version']);
                    }
                    $item = $this->catalog->slot($examId, $candidate, $review);
                    if ($item === null) {
                        throw new ConflictException('出題可能な問題が変更されました。');
                    }
                    // The immutable inclusion already pins the group, material and member position.
                    unset($candidate['group_id'], $candidate['group_size'], $candidate['group_position']);
                    $slots[count($slots) + 1] = $candidate + [
                        'id' => Text::uuid(), 'choices' => $item->newOrder($settings['shuffle_choices']),
                        'excluded' => false,
                    ];
                }
                $id = Text::uuid();
                $session = [
                    'id' => $id, 'exam_id' => (int)$examRow['id'],
                    'certification_id' => (int)$examRow['certification_id'],
                    'certification_code' => $cert, 'exam_code' => $exam, 'certification' => $examRow['certification'],
                    'exam' => $examRow['name'], 'question_code' => $question, 'mode' => $mode,
                    'settings' => $settings, 'slots' => $slots,
                    'answers' => [], 'revision' => 1, 'position' => 1, 'screen' => 'question',
                    'status' => 'IN_PROGRESS', 'reason' => null, 'started_at' => time(), 'ended_at' => null,
                ];
                if ($review) {
                    $session['slot_uuids'] = array_map(static fn(array $slot): string => $slot['id'], $slots);
                }
                $data['sessions'][$id] = $session;
                if ($mode === 'PRACTICE' && !$quick) {
                    $data['preferences'][$session['exam_id']] = $settings;
                }
                $data['operations'][$idempotency] = [$fingerprint, $id];
                unset($data['shortage_offers'][$idempotency]);
                $this->store->save($data);
                $this->analyticsEvents = [match (true) {
                    $mock => 'test_start', $review => 'review_start', default => 'practice_start',
                }];

                return ['session' => $session];
            });
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Read the owned exercise and apply current publication restrictions.
     *
     * @param string $id Exercise UUID.
     * @param bool $clearExpiredCookie Clear an expired guest identity for session navigation.
     * @return array{array<string,mixed>, array<int,int>, int|null} Projected state, bookmarks, and prior position.
     */
    public function read(string $id, bool $clearExpiredCookie = true): array
    {
        try {
            $data = $this->store->open(expire: false, scope: [
                'ids' => [$id], 'clearExpiredCookie' => $clearExpiredCookie,
            ]);
            $session = $this->owned($data, $id);
            $previousPosition = $session['status'] === 'TERMINATED' ? null : $session['position'];
            $this->refresh($session);

            return [$session, $data['bookmarks'] ?? [], $previousPosition];
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Load exercise settings for one exam version.
     *
     * @param int $exam Exam version identifier.
     * @return array<string, mixed>
     */
    public function preferences(int $exam): array
    {
        try {
            $data = $this->store->open(expire: false, scope: ['clearExpiredCookie' => true]);

            return $data['preferences'][$exam] ?? self::settings([]);
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Check the current learner's bookmark without recording guest activity.
     *
     * @param int $question Question identifier.
     * @return bool
     */
    public function isBookmarked(int $question): bool
    {
        try {
            $data = $this->store->open(expire: false);

            return isset($data['bookmarks'][$question]);
        } catch (GoneException) {
            return false;
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Read My Page's full learning scope in the actor's read-only snapshot.
     *
     * @param bool $byProgress Sort qualifications by the displayed exam's progress.
     * @param int|null $bookmarkPage Requested bookmark page, or null for the learning tab.
     * @return array<string,mixed>
     */
    public function dashboard(bool $byProgress, ?int $bookmarkPage = null): array
    {
        $data = $this->store->open(expire: false, scope: ['snapshot' => true, 'clearExpiredCookie' => false]);
        try {
            return $this->withReadSnapshot(fn(): array => $bookmarkPage === null
                ? $this->dashboardData($data ?? [], $byProgress) : [
                'bookmarked' => count($data['bookmarks'] ?? []),
                'bookmarks' => $this->dashboardBookmarks($data ?? [], $bookmarkPage),
            ] + $this->guestRetention($data ?? []));
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Project the owned bookmark page and its removal form bases from the same snapshot.
     *
     * @param array<string,mixed> $data Owned learning state.
     * @param int $page Requested bookmark page.
     * @return array{page:int,pages:int,items:list<array<string,mixed>>}
     */
    private function dashboardBookmarks(array $data, int $page): array
    {
        $result = $this->bookmarkPage($data['bookmarks'] ?? [], $page);
        if (!$result['items']) {
            return $result;
        }
        $prompts = $this->catalog->individualBookmarkPrompts(array_map('intval', array_column($result['items'], 'id')));
        $codes = [];
        foreach ($result['items'] as $item) {
            foreach ($this->bookmarkHashes($item['code']) as $hash) {
                $codes[$hash] = $item['code'];
            }
        }
        $operations = $this->store instanceof MemberStore
            ? $this->store->bookmarkOperations(array_keys($codes))
            : array_map(static fn(array $receipt): string => $receipt[0], $data['operations'] ?? []);
        $bases = [];
        foreach ($operations as $operation => $hash) {
            if (isset($codes[$hash])) {
                $bases[$codes[$hash]] = $operation;
            }
        }
        foreach ($result['items'] as &$item) {
            $item['prompt'] = $prompts[$item['id']] ?? null;
            $item['bookmark_base'] = $bases[$item['code']] ?? '';
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $data Owned data from the current snapshot.
     * @param bool $byProgress Sort qualifications by the displayed exam's progress.
     * @return array<string,mixed>
     */
    private function dashboardData(array $data, bool $byProgress): array
    {
        $bookmarks = $data['bookmarks'] ?? [];
        $sessions = $data['sessions'] ?? [];
        $exams = $this->studiedExams($sessions);
        $qualified = [];
        foreach ($exams as $exam) {
            $exam['last_studied_at'] = (int)$exam['last_studied_at'];
            $qualified[(int)$exam['certification_id']][] = $exam;
        }
        $standards = $this->catalog->standardExams(array_keys($qualified));
        $projected = (new EffectiveAnswers($this->catalog))->projectExams(array_values(array_unique(array_map(
            'intval',
            [...array_column($exams, 'exam_id'), ...array_column($standards, 'id')],
        ))), $data, $this->store);
        $answered = 0;
        $cards = [];
        foreach ($qualified as $certification => $versions) {
            usort($versions, static function (array $a, array $b): int {
                return [$b['last_studied_at'], $b['exam_id']] <=> [$a['last_studied_at'], $a['exam_id']];
            });
            $latest = $versions[0];
            $standard = $standards[$certification] ?? null;
            $id = (int)($standard['id'] ?? $latest['exam_id']);
            $projection = $projected[$id];
            $progress = ['completed' => count($projection['answers']), 'total' => count($projection['questions'])];
            foreach ($versions as $version) {
                $answered += count($projected[$version['exam_id']]['answers']);
            }
            $cards[] = [
                'certification' => $latest['certification'], 'certification_code' => $latest['certification_code'],
                'exam' => $standard['name'] ?? $latest['exam'],
                'exam_code' => $standard['code'] ?? $latest['exam_code'],
                'standard' => $standard !== null, 'test_enabled' => (bool)($standard['test_enabled'] ?? false),
                'last_studied_at' => $latest['last_studied_at'], 'progress' => $progress,
                'rate' => $progress['total'] ? $progress['completed'] / $progress['total'] : -1,
                'review' => array_map('count', self::reviewSets($projection, $bookmarks)),
                'other_versions' => $standard === null ? $versions : array_filter(
                    $versions,
                    static fn(array $exam): bool => (int)$exam['exam_id'] !== $id,
                ),
            ];
        }
        usort($cards, static fn(array $a, array $b): int => ($byProgress ? $b['rate'] <=> $a['rate'] : 0)
            ?: $b['last_studied_at'] <=> $a['last_studied_at']
            ?: ($a['certification_code'] <=> $b['certification_code']));

        return [
            'cards' => $cards, 'answered' => $answered, 'bookmarked' => count($bookmarks),
            'resumable' => $this->dashboardExercises($sessions, false),
            'recent' => $this->dashboardExercises($sessions, true),
        ] + $this->guestRetention($data);
    }

    /**
     * @param array<array<string,mixed>> $sessions Stored guest exercises.
     * @param bool $terminal Select history rather than resumable exercises.
     * @return list<array<string,mixed>>
     */
    private function dashboardExercises(array $sessions, bool $terminal): array
    {
        if ($this->store instanceof MemberStore) {
            $batches = $this->store->dashboardSessions($terminal);
        } else {
            $sessions = array_filter(
                $sessions,
                static fn(array $s): bool => Progress::terminal($s['status']) === $terminal,
            );
            $date = static fn(array $s): int => $terminal ? ($s['ended_at'] ?? $s['started_at']) : $s['started_at'];
            usort($sessions, static fn(array $a, array $b): int => [$date($b), $b['id']] <=> [$date($a), $a['id']]);
            $batches = [$sessions];
        }
        $rows = [];
        foreach ($batches as $batch) {
            $visible = $this->visibleForSessions($batch);
            foreach ($batch as $session) {
                $this->refresh($session, visible: $visible[$session['exam_id']] ?? []);
                $result = $terminal ? Progress::result($session) : Progress::state($session);
                $hiddenResult = $terminal && !isset($session['test_result'])
                    && ($session['reason'] === 'PUBLICATION_STOPPED'
                        || $result['question_count'] === $result['excluded_count']);
                if ($hiddenResult || (!$terminal && !in_array($session['status'], ['IN_PROGRESS', 'PAUSED'], true))) {
                    continue;
                }
                $rows[] = $result + array_intersect_key($session, array_flip([
                    'certification', 'exam', 'mode', 'started_at', 'ended_at',
                ]));
                if ($terminal && count($rows) === 5) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * Read recent sessions and, on a catalog detail, current learning progress.
     *
     * @param bool $bounded Use the recent session limit and add current progress.
     * @param int|null $exam Restrict the overview to one exam and its resumable exercises.
     * @return array{sessions:list<array<string,mixed>>,recent:array<string,string>,
     *     history:list<array<string,mixed>>,expires_at:int|null,statistics:array<int,array<string,mixed>>,
     *     retained_answers:int,domains:array<int,array{name:string,count:int}>}
     */
    public function overview(bool $bounded = false, ?int $exam = null): array
    {
        $scope = ['overview' => true, 'recentOnly' => $bounded, 'snapshot' => $bounded];
        if ($exam !== null) {
            $scope['overviewExam'] = $exam;
        }
        try {
            try {
                $data = $this->store->open(expire: false, scope: $scope + ['clearExpiredCookie' => !$bounded]);
            } catch (GoneException $exception) {
                if ($exam === null) {
                    throw $exception;
                }
                $data = null;
            }
            $read = fn(): array => $this->overviewData($data ?? [], $bounded, $exam);

            return $bounded ? $this->withReadSnapshot($read) : $read();
        } finally {
            $this->store->abort();
        }
    }

    /**
     * @param array<string,mixed> $data Owned data from the current snapshot.
     * @param bool $bounded Include current progress.
     * @param int|null $exam Selected catalog exam.
     * @return array{sessions:list<array<string,mixed>>,recent:array<string,string>,
     *     history:list<array<string,mixed>>,expires_at:int|null,statistics:array<int,array<string,mixed>>,
     *     retained_answers:int,domains:array<int,array{name:string,count:int}>}
     */
    private function overviewData(array $data, bool $bounded, ?int $exam): array
    {
        $stored = $data['sessions'] ?? [];
        if ($exam !== null && $this->store instanceof GuestStore) {
            $stored = array_filter(
                $stored,
                static fn(array $session): bool => $session['exam_id'] === $exam
                    && in_array($session['status'], ['IN_PROGRESS', 'PAUSED'], true),
            );
        }
        $visible = $bounded ? $this->visibleForSessions($stored) : null;
        $recent = $sessions = $history = [];
        foreach (array_reverse($stored, true) as $session) {
            $this->refresh($session, visible: $visible === null ? null : ($visible[$session['exam_id']] ?? []));
            if (
                !isset($session['test_result']) && ($session['reason'] === 'PUBLICATION_STOPPED'
                || ($bounded && !array_filter(
                    $session['slots'],
                    static fn(array $slot): bool => !$slot['excluded'],
                )))
            ) {
                continue;
            }
            $recent[$session['certification_code']] ??= $session['certification'];
            $history[] = Progress::result($session) + [
                'started_at' => $session['started_at'], 'certification' => $session['certification'],
                'exam' => $session['exam'], 'mode' => $session['mode'],
                'exam_id' => $session['exam_id'], 'exam_code' => $session['exam_code'],
                'certification_code' => $session['certification_code'],
                'ended_at' => $session['ended_at'],
            ];
            if (in_array($session['status'], ['IN_PROGRESS', 'PAUSED'], true)) {
                $sessions[] = $session;
            }
        }

        $statistics = $domains = [];
        if ($bounded) {
            $exams = $exam !== null ? [['exam_id' => $exam]] : $this->learningExams($stored);
            $effective = new EffectiveAnswers($this->catalog);
            $projections = $exam === null ? $effective->projectExams(
                array_map('intval', array_column($exams, 'exam_id')),
                $data,
                $this->store,
            ) : [$exam => $effective->project($exam, $data, $this->store)];
            foreach ($exams as $item) {
                $id = (int)$item['exam_id'];
                $projection = $projections[$id];
                $statistics[$id] = $item + LearningStatistics::summary($projection) + [
                    'review' => array_map('count', self::reviewSets($projection, $data['bookmarks'] ?? [])),
                ];
                if ($exam !== null) {
                    foreach ($this->domainStatistics($exam, $projection) as $domainId => $domain) {
                        $domains[$domainId] = ['name' => $domain['name'], 'count' => $domain['progress']['total']];
                    }
                }
            }
        }

        return [
            'sessions' => $sessions, 'recent' => $recent, 'history' => $history,
            'statistics' => $statistics, 'domains' => $domains,
        ] + $this->guestRetention($data);
    }

    /**
     * @param array<string,mixed> $data Owned data from the current snapshot.
     * @return array{expires_at:int|null,retained_answers:int}
     */
    private function guestRetention(array $data): array
    {
        $expires = isset($data['created_at'], $data['activity_at']) && $this->store instanceof GuestStore
            ? min((int)$data['created_at'] + 604800, (int)$data['activity_at'] + 86400) : null;
        $retainedAnswers = $expires === null ? 0 : array_sum(array_map(
            static fn(array $session): int => $session['mode'] === self::MOCK_TEST && !isset($session['test_result'])
                ? 0 : count($session['answers']),
            $data['sessions'],
        ));

        return ['expires_at' => $expires, 'retained_answers' => $retainedAnswers];
    }

    /**
     * @param array<array<string,mixed>> $sessions Guest sessions in the current snapshot.
     * @return list<array<string,mixed>>
     */
    private function learningExams(array $sessions): array
    {
        return $this->store instanceof MemberStore ? $this->store->learningExams()
            : $this->catalog->learningExams(array_values(array_unique(array_column($sessions, 'exam_id'))));
    }

    /**
     * Reuse the learning dates from both storage adapters at qualification level.
     *
     * @param array<array<string,mixed>> $sessions Guest sessions in the current snapshot.
     * @param bool $includeStoppedVersions Include historical activity for still-public qualifications.
     * @return list<array<string,mixed>>
     */
    private function studiedExams(array $sessions, bool $includeStoppedVersions = false): array
    {
        if ($this->store instanceof MemberStore) {
            return $this->store->learningExams($includeStoppedVersions);
        }
        $dates = [];
        foreach ($sessions as $session) {
            $id = $session['exam_id'];
            $date = max($session['started_at'], $session['ended_at'] ?? 0, $session['last_studied_at'] ?? 0);
            foreach ($session['answers'] as $answer) {
                $date = max($date, (int)strtotime($answer['answered_at']));
            }
            $dates[$id] = max($date, $dates[$id] ?? 0);
        }
        $exams = $this->catalog->learningExams(array_keys($dates), $includeStoppedVersions);
        foreach ($exams as &$exam) {
            $exam['last_studied_at'] = $dates[$exam['exam_id']];
        }

        return $exams;
    }

    /**
     * Read detailed member statistics and review counts in one snapshot.
     *
     * @param string $certification Public certification code.
     * @param string $version Public exam version code.
     * @return array<string,mixed>
     */
    public function statistics(string $certification, string $version): array
    {
        if (!$this->store instanceof MemberStore) {
            throw new ForbiddenException('詳細学習状況の閲覧には会員ログインが必要です。');
        }
        $data = $this->store->open(expire: false, scope: ['snapshot' => true]);
        try {
            $exam = $this->catalog->exam($certification, $version);
            $id = (int)$exam['id'];
            $projection = (new EffectiveAnswers($this->catalog))->project($id, $data, $this->store);

            return [
                'exam' => $exam,
                'metrics' => LearningStatistics::counts($projection),
                'domains' => $this->domainStatistics($id, $projection),
                'review' => array_map('count', self::reviewSets($projection, $data['bookmarks'])),
            ];
        } finally {
            $this->store->abort();
        }
    }

    /**
     * @param int $exam Selected exam version.
     * @param Projection $projection Its current question and answer sets.
     * @return array<int, array{name:string,progress:array{completed:int,total:int},latest_correct:int}>
     */
    private function domainStatistics(int $exam, array $projection): array
    {
        return LearningStatistics::domains(
            $projection,
            $this->catalog->domains($exam),
            $projection['questions'] ? $this->catalog->domainMemberships($exam) : [],
        );
    }

    /**
     * @param array{certification:string,version:string,mode:string,page:int} $filters History filters.
     * @return array<string,mixed> Server-rendered history page.
     */
    public function history(array $filters): array
    {
        $store = $this->store;
        if (!$store instanceof MemberStore) {
            throw new ForbiddenException('学習履歴の閲覧には会員ログインが必要です。');
        }
        $data = $store->open(expire: false, scope: ['history' => $filters, 'snapshot' => true]);
        try {
            $sessions = $data['sessions'] ?? [];
            $visible = $this->visibleForSessions($sessions);
            $rows = [];
            foreach ($sessions as $session) {
                $rows[] = $this->historySummary($session, $visible) + [
                    'id' => $session['id'], 'certification' => $session['certification'], 'exam' => $session['exam'],
                    'mode' => $session['mode'], 'started_at' => $session['started_at'],
                    'certification_code' => $session['certification_code'], 'exam_code' => $session['exam_code'],
                ];
            }

            return [
                'rows' => $rows, 'exams' => $data['history_exams'],
                'page' => $data['history_page'], 'pages' => $data['history_pages'],
            ];
        } finally {
            $store->abort();
        }
    }

    /**
     * @param string $id Owned exercise identifier.
     * @return array<string,mixed> Stored result and read-only publication state.
     */
    public function historyDetail(string $id): array
    {
        $store = $this->store;
        if (!$store instanceof MemberStore) {
            throw new ForbiddenException('学習履歴の閲覧には会員ログインが必要です。');
        }
        $data = $store->open(expire: false, scope: ['ids' => [$id], 'snapshot' => true]);
        try {
            $session = $this->owned($data, $id);
            $visible = $this->visibleForSessions([$session]);
            $questions = $this->catalog->historyQuestions(
                $session['exam_id'],
                $session['slots'],
                $visible[$session['exam_id']] ?? [],
            );

            $projection = (new EffectiveAnswers($this->catalog))->project(
                $session['exam_id'],
                $data,
                $store,
                questionIds: array_values(array_unique(array_column($session['answers'], 'question_id'))),
            );
            $effectiveIds = [];
            foreach ($projection['answers'] as $answers) {
                foreach ($answers as $answer) {
                    $effectiveIds[$answer['id']] = true;
                }
            }

            return [
                'session' => $session, 'questions' => $questions, 'effectiveIds' => $effectiveIds,
                'summary' => $this->historySummary($session, $visible),
            ];
        } finally {
            $store->abort();
        }
    }

    /**
     * Recheck a single history slot for a request to read its media.
     *
     * @param string $id Exercise UUID.
     * @param int $position One-based exercise position.
     * @return array{question:array{version_id:int,body:string,choices:array<int,string>},selected:list<int>}
     */
    public function historyMediaQuestion(string $id, int $position): array
    {
        $store = $this->store;
        if (!$store instanceof MemberStore) {
            throw new ForbiddenException('学習履歴の閲覧には会員ログインが必要です。');
        }
        $data = $store->open(expire: false, scope: ['ids' => [$id], 'snapshot' => true]);
        try {
            $session = $this->owned($data, $id);
            $slot = $session['slots'][$position] ?? null;
            if ($slot === null || $slot['excluded']) {
                throw new NotFoundException();
            }
            $exam = $session['exam_id'];
            $visible = $this->catalog->visibleVersionsForExams([$exam], [$slot['inclusion']]);
            $questions = $this->catalog->historyQuestions($exam, [$position => $slot], $visible[$exam] ?? []);
            if (!isset($questions[$position])) {
                throw new NotFoundException();
            }

            return [
                'question' => $questions[$position], 'selected' => $session['answers'][$position]['selected'] ?? [],
            ];
        } finally {
            $store->abort();
        }
    }

    /**
     * @param array<string,mixed> $session Original exercise state.
     * @param array<int,array<int,int>> $visible Pinned versions visible by exam.
     * @return array<string,mixed>
     */
    private function historySummary(array $session, array $visible): array
    {
        $resumption = $session;
        $this->refresh($resumption, visible: $visible[$session['exam_id']] ?? []);
        foreach (array_keys($session['answers']) as $position) {
            $session['slots'][$position]['excluded'] = false;
        }

        return [
            'resumable' => in_array($resumption['status'], ['IN_PROGRESS', 'PAUSED'], true),
        ] + Progress::result($session);
    }

    /**
     * @param array<array<string,mixed>> $sessions Stored exercise sessions.
     * @return array<int,array<int,int>>
     */
    private function visibleForSessions(array $sessions): array
    {
        $inclusions = [];
        foreach ($sessions as $session) {
            foreach ($session['slots'] as $slot) {
                if (!$slot['excluded']) {
                    $inclusions[$slot['inclusion']] = (int)$slot['inclusion'];
                }
            }
        }

        return $this->catalog->visibleVersionsForExams(
            array_values(array_unique(array_map('intval', array_column($sessions, 'exam_id')))),
            array_values($inclusions),
        );
    }

    /**
     * Apply a revision-checked operation under the learner storage lock.
     *
     * @param string $id Exercise UUID.
     * @param string $action Requested operation.
     * @param array<string, mixed> $input Submitted operation fields.
     * @return array<string, mixed>
     */
    public function mutate(string $id, string $action, array $input): array
    {
        $id = self::uuid($id);
        $this->analyticsEvents = [];
        $answer = $action === 'answer';
        $draft = $action === 'draft';
        $submit = $action === 'submit';
        $op = self::uuid($input[$answer ? 'answer_id' : 'operation_id'] ?? null);
        $revision = self::number($input['revision'] ?? null);
        $position = $answer || $draft || $action === 'navigate' ? self::number($input['position'] ?? null) : null;
        $confidence = $answer || $draft ? ($input['confidence'] ?? null) : null;
        $selected = $input['selected_choice_ids'] ?? [];
        $confirmed = $input['confirmed_unanswered'] ?? false;
        if ($submit && !in_array($confirmed, [true, false, '1', '0'], true)) {
            throw new BadRequestException('未回答の確認が無効です。');
        }
        if ($answer || $draft) {
            if (!is_array($selected) || !array_is_list($selected) || count($selected) > 20) {
                throw new BadRequestException('選択肢が無効です。');
            }
            $selected = array_map(self::number(...), $selected);
            sort($selected);
        }
        $fields = [$id, $action, $position, $selected, $confidence];
        if ($draft || $submit) {
            $fields[] = $revision;
            $fields[] = $confirmed === true || $confirmed === '1';
        }
        $hash = $this->fingerprint($fields);
        $data = $this->store->open(scope: ['ids' => [$id], 'operation' => $op, 'write' => true]);
        if ($data === null) {
            throw new NotFoundException('演習が見つかりません。');
        }
        try {
            $session = $this->withPublicationLock(function () use (
                $data,
                $id,
                $op,
                $hash,
                $revision,
                $action,
                $position,
                $selected,
                $confidence,
                $draft,
                $submit,
                $confirmed,
            ): array {
                $session = $this->owned($data, $id);
                $mock = $session['mode'] === self::MOCK_TEST;
                if (($mock && $action === 'answer') || (!$mock && ($draft || $submit))) {
                    throw new BadRequestException('演習モードに対応しない操作です。');
                }
                if ($mock && $this->receipt($data, $op, $hash, strict: true) !== null) {
                    if ($draft && isset($data['operations'][$op][2])) {
                        $session['accepted_state'] = $data['operations'][$op][2];
                    }

                    return $session;
                }
                if ($mock && ($draft || $submit) && $session['status'] !== 'IN_PROGRESS') {
                    throw new ConflictException('現在の状態では実力テストを変更できません。');
                }
                if ($mock && $session['revision'] !== $revision) {
                    throw new ConflictException('別の操作が先に保存されました。最新の状態を確認してください。');
                }
                $before = $session;
                $this->refresh($session, true);
                $replayed = $this->receipt($data, $op, $hash) !== null;
                $canNavigate = $action === 'navigate' && $session['status'] === 'IN_PROGRESS'
                    && ($mock ? isset($session['slots'][$position]) && !$session['slots'][$position]['excluded']
                        : in_array($position, Progress::navigation($session, $session['position']), true));
                // Persist new exclusions with navigation when the current position and target are still usable.
                if (
                    $session !== $before && !($mock && $submit)
                    && !($canNavigate && !$replayed && $session['position'] === $before['position']
                        && $session['revision'] === $revision)
                ) {
                    $session['revision']++;
                    $data['sessions'][$id] = $session;
                    $this->store->save($data, false);

                    return $session + ['publication_changed' => !$replayed];
                }
                if ($replayed) {
                    return $session;
                }
                if ($action === 'answer' && !empty($session['slots'][$position]['excluded'])) {
                    throw new ContentSuspended('この問題は公開を停止しました。');
                }
                if ($session['revision'] !== $revision) {
                    throw new ConflictException('別の操作が先に保存されました。最新の状態を確認してください。');
                }
                $active = $session['status'] === 'IN_PROGRESS';
                if ($draft) {
                    $slot = $session['slots'][$position] ?? throw new NotFoundException();
                    $question = $slot['excluded'] ? null : $this->catalog->slot($session['exam_id'], $slot);
                    if ($question === null) {
                        throw new ContentSuspended('この問題は公開を停止しました。');
                    }
                    try {
                        $selected = $question->validateSelection($selected, $confidence, allowClear: true);
                    } catch (InvalidArgumentException $exception) {
                        throw new BadRequestException($exception->getMessage());
                    }
                    $session['drafts'][$position] = [
                        'selected' => $selected, 'confidence' => $selected ? $confidence : null,
                    ];
                } elseif ($submit) {
                    $this->submitMock($data, $session, $confirmed === true || $confirmed === '1');
                } elseif (
                    $action === 'answer' && $active && $session['screen'] === 'question'
                    && $position === $session['position'] && !isset($session['answers'][$position])
                ) {
                    $slot = $session['slots'][$position];
                    $question = $this->catalog->slot($session['exam_id'], $slot);
                    if ($question === null) {
                        throw new ConflictException('この問題は公開を停止しました。');
                    }
                    try {
                        $grade = $question->grade(
                            $selected,
                            $confidence,
                            fn() => $this->catalog->explanations->requireReady($slot['version']),
                        );
                    } catch (InvalidArgumentException $exception) {
                        throw new BadRequestException($exception->getMessage());
                    }
                    if ($this->store instanceof GuestStore) {
                        Progress::makeAnswerSpace($data);
                        $data['answer_order'] = ($data['answer_order'] ?? 0) + 1;
                        $grade['guest_order'] = $data['answer_order'];
                    }
                    $session['answers'][$position] = $grade + [
                        'id' => $op, 'session_id' => $id, 'slot_id' => $slot['id'], 'question_id' => $slot['question'],
                        'certification_id' => $session['certification_id'], 'answered_at' => gmdate('c'),
                        'sequence' => count($session['answers']) + 1, 'valid' => true,
                    ];
                    $session['screen'] = 'explanation';
                    if (Progress::next($session) === null) {
                        $this->end($session, 'COMPLETED', 'ALL_ANSWERED');
                    }
                } elseif ($canNavigate) {
                    $session['position'] = $position;
                    $session['screen'] = !$mock && isset($session['answers'][$position]) ? 'explanation' : 'question';
                } elseif ($action === 'pause' && $active) {
                    $session['status'] = 'PAUSED';
                } elseif ($action === 'resume' && $session['status'] === 'PAUSED') {
                    $session['status'] = 'IN_PROGRESS';
                } elseif ($action === 'terminate' && ($active || $session['status'] === 'PAUSED')) {
                    $this->end($session, 'TERMINATED', 'USER_TERMINATED');
                    if ($mock) {
                        $session['drafts'] = [];
                    }
                } else {
                    if ($mock || $session['reason'] !== 'PUBLICATION_STOPPED') {
                        throw new ConflictException('現在の演習状態ではこの操作を行えません。');
                    }
                }
                $session['revision']++;
                if ($this->store instanceof GuestStore) {
                    $session['last_studied_at'] = time();
                }
                $data['sessions'][$id] = $session;
                $data['operations'][$op] = $draft ? [$hash, $id, Progress::state($session)] : [$hash, $id];
                $this->store->save($data);
                if ($action === 'answer' && ($session['answers'][$position]['id'] ?? null) === $op) {
                    $this->analyticsEvents = ['answer_submit'];
                    if ($session['reason'] === 'ALL_ANSWERED') {
                        $this->analyticsEvents[] = 'practice_complete';
                    }
                } elseif ($submit && $session['status'] === 'COMPLETED') {
                    $this->analyticsEvents = ['test_submit'];
                }

                return $session;
            });
            if (!empty($session['publication_changed']) && $session['reason'] !== 'PUBLICATION_STOPPED') {
                if ($action === 'answer' && !empty($session['slots'][$position]['excluded'])) {
                    throw new ContentSuspended('この問題は公開を停止しました。');
                }
                throw new ConflictException('出題内容が変更されました。最新の状態を確認してください。');
            }

            return $session;
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Grade pinned slots and freeze the result inside the existing write boundary.
     *
     * @param array<string,mixed> $data Locked learner data.
     * @param array<string,mixed> $session Owned exercise.
     * @param bool $confirmed Whether the learner confirmed leaving slots unanswered.
     */
    private function submitMock(array &$data, array &$session, bool $confirmed): void
    {
        $eligible = array_filter($session['slots'], static fn(array $slot): bool => !$slot['excluded']);
        $drafts = array_intersect_key(
            array_filter($session['drafts'] ?? [], static fn(array $draft): bool => $draft['selected'] !== []),
            $eligible,
        );
        if (count($drafts) < count($eligible) && !$confirmed) {
            throw new ConflictException('未回答の問題が残っています。件数を確認してから提出してください。');
        }
        if ($this->store instanceof GuestStore) {
            Progress::makeAnswerSpace($data, count($drafts));
        }
        $now = OperationContext::now($this->catalog->connection());
        foreach ($eligible as $position => $slot) {
            $this->catalog->explanations->requireReady($slot['version']);
            $question = $this->catalog->slot($session['exam_id'], $slot);
            if ($question === null) {
                throw new ContentSuspended('出題内容が変更されました。');
            }
            if (!isset($drafts[$position])) {
                continue;
            }
            $draft = $drafts[$position];
            try {
                $grade = $question->grade($draft['selected'], $draft['confidence']);
            } catch (InvalidArgumentException $exception) {
                throw new BadRequestException($exception->getMessage());
            }
            if ($this->store instanceof GuestStore) {
                $data['answer_order'] = ($data['answer_order'] ?? 0) + 1;
                $grade['guest_order'] = $data['answer_order'];
            }
            $session['answers'][$position] = $grade + [
                'id' => Text::uuid(), 'session_id' => $session['id'], 'slot_id' => $slot['id'],
                'question_id' => $slot['question'], 'certification_id' => $session['certification_id'],
                'answered_at' => gmdate('c', $now), 'sequence' => $position, 'valid' => true,
            ];
        }
        if ($eligible) {
            $this->end($session, 'COMPLETED', 'SUBMITTED');
        }
        $session['ended_at'] = $now;
        $session['drafts'] = [];
        $session['test_result'] = [
            'id' => Text::uuid(),
            'submitted_at' => $now,
            'counts' => MockTestResult::counts($session['slots'], $session['answers']),
            'domains' => $this->catalog->testDomainResults($session),
        ];
    }

    /**
     * Read the latest accepted bookmark operation without recording activity.
     *
     * @param string $code Public catalog code.
     */
    public function bookmarkBase(string $code): string
    {
        $hashes = $this->bookmarkHashes($code);
        try {
            $data = $this->store->open(expire: false, scope: ['bookmarkHashes' => $hashes, 'snapshot' => true]);

            return $this->latestBookmarkOperation($data ?? [], $hashes);
        } catch (GoneException) {
            // A rendered form can still submit through the usual guest expiration handling.
            return '';
        } finally {
            $this->store->abort();
        }
    }

    /** @return array{string,string} The existing receipt fingerprints for removal and registration. */
    private function bookmarkHashes(string $code): array
    {
        return [$this->fingerprint(['bookmark', $code, false]), $this->fingerprint(['bookmark', $code, true])];
    }

    /**
     * @param array<string,mixed> $data Current learner state under the store lock or snapshot.
     * @param array{string,string} $hashes Receipt fingerprints for this question.
     */
    private function latestBookmarkOperation(array $data, array $hashes): string
    {
        if (isset($data['bookmark_base'])) {
            return $data['bookmark_base'];
        }
        foreach (array_reverse($data['operations'] ?? [], true) as $id => $receipt) {
            if (in_array($receipt[0], $hashes, true)) {
                return $id;
            }
        }

        return '';
    }

    /**
     * Store a question identity and preserve operation ordering.
     *
     * @param string $code Public catalog code.
     * @param bool $enabled Enabled.
     * @param array<string, mixed> $input Submitted operation fields.
     * @param string|null $base Latest bookmark operation at issuance, absent in legacy contexts.
     * @return void
     */
    public function bookmark(string $code, bool $enabled, array $input, ?string $base): void
    {
        $op = self::uuid($input['operation_id'] ?? null);
        $hashes = $this->bookmarkHashes($code);
        $scope = ['operation' => $op, 'write' => true];
        if ($base !== null) {
            $scope['bookmarkHashes'] = $hashes;
        }
        $data = $this->store->open(create: $enabled, scope: $scope);
        try {
            if ($data === null) {
                throw new NotFoundException();
            }
            $this->withPublicationLock(function () use ($code, $enabled, $data, $op, $base, $hashes): void {
                $hash = $hashes[(int)$enabled];
                if ($this->receipt($data, $op, $hash) === null) {
                    if ($base === null || $this->latestBookmarkOperation($data, $hashes) !== $base) {
                        throw new ConflictException('別の操作でブックマークが更新されました。最新の状態を確認してください。');
                    }
                    if ($enabled) {
                        [$exam, $question] = $this->catalog->individual($code);
                        $item = $question->beforeAnswer($question->newOrder(false));
                        $slot = ['inclusion' => $item['inclusion_id'], 'version' => $item['version_id']];
                        if (!$this->eligible((int)$exam['id'], $slot, true)) {
                            throw new NotFoundException('公開中の問題が見つかりません。');
                        }
                        $key = $item['id'];
                    } else {
                        $key = $this->catalog->bookmarkIdentity($code);
                        if ($key === null) {
                            throw new NotFoundException('ブックマーク対象の問題が見つかりません。');
                        }
                        if (!isset($data['bookmarks'][$key])) {
                            // Preserve the existing visibility requirement when no owned bookmark exists.
                            $this->catalog->individual($code);
                        }
                    }
                    if (
                        $this->store instanceof GuestStore
                        && $enabled && !isset($data['bookmarks'][$key]) && count($data['bookmarks']) >= 100
                    ) {
                        throw new ConflictException('ブックマークは100件までです。登録済みの問題を解除してください。');
                    }
                    if ($enabled) {
                        $data['bookmarks'][$key] ??= time();
                    } else {
                        unset($data['bookmarks'][$key]);
                    }
                    $data['operations'][$op] = [$hash, 'bookmark'];
                    $this->store->save($data);
                }
            });
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Read the learner's qualification cards without persisting any learning state.
     *
     * @param bool $byIncorrect Sort by the number of currently exercisable incorrect questions.
     * @return array{current:list<array<string,mixed>>,past:list<array<string,mixed>>,featured:array<string,mixed>|null}
     */
    public function reviewDashboard(bool $byIncorrect): array
    {
        $data = $this->store->open(expire: false, scope: ['snapshot' => true, 'clearExpiredCookie' => false]);
        try {
            return $this->withReadSnapshot(fn(): array => $this->reviewDashboardData($data ?? [], $byIncorrect));
        } finally {
            $this->store->abort();
        }
    }

    /**
     * @param array<string,mixed> $data Owned snapshot.
     * @param bool $byIncorrect Sort by incorrect count first.
     * @return array{current:list<array<string,mixed>>,past:list<array<string,mixed>>,featured:array<string,mixed>|null}
     */
    private function reviewDashboardData(array $data, bool $byIncorrect): array
    {
        $qualifications = [];
        foreach ($this->studiedExams($data['sessions'] ?? [], includeStoppedVersions: true) as $exam) {
            $id = (int)$exam['certification_id'];
            $qualifications[$id] ??= [
                'certification' => $exam['certification'], 'certification_code' => $exam['certification_code'],
                'last_studied_at' => 0.0, 'activity_at' => 0.0,
            ];
            $date = max($qualifications[$id]['last_studied_at'], (float)$exam['last_studied_at']);
            $qualifications[$id]['last_studied_at'] = $qualifications[$id]['activity_at'] = $date;
        }
        $bookmarks = $data['bookmarks'] ?? [];
        foreach (array_chunk(array_map('intval', array_keys($bookmarks)), 500) as $ids) {
            foreach ($this->catalog->bookmarkIdentities($ids) as $question => $identity) {
                $id = (int)$identity['certification_id'];
                if (
                    $identity['certification_status'] !== 'PUBLISHED' || isset($qualifications[$id]['last_studied_at'])
                ) {
                    continue;
                }
                $qualifications[$id] ??= [
                    'certification' => $identity['certification'],
                    'certification_code' => $identity['certification_code'],
                    'last_studied_at' => null, 'activity_at' => 0.0,
                ];
                $qualifications[$id]['activity_at'] = max($qualifications[$id]['activity_at'], $bookmarks[$question]);
            }
        }

        $standards = $this->catalog->standardExams(array_keys($qualifications));
        $projections = (new EffectiveAnswers($this->catalog))->projectExams(
            array_map('intval', array_column($standards, 'id')),
            $data,
            $this->store,
        );
        $cutoff = (float)(new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))
            ->modify('-30 days')->format('U.u');
        $current = $past = [];
        foreach ($qualifications as $id => $card) {
            $standard = $standards[$id] ?? null;
            $projection = $standard === null
                ? ['questions' => [], 'answers' => []] : $projections[(int)$standard['id']];
            $card['review'] = array_map('count', self::reviewSets($projection, $bookmarks));
            $card['setup'] = ['certification_code' => $card['certification_code']];
            if ($standard !== null) {
                $card['setup'] += ['exam_version_code' => $standard['code'], 'standard_review' => '1'];
            }
            if ($card['activity_at'] >= $cutoff) {
                $current[] = $card;
            } else {
                $past[] = $card;
            }
        }
        $recentFirst = static fn(array $a, array $b): int => $b['activity_at'] <=> $a['activity_at']
            ?: strcmp($a['certification_code'], $b['certification_code']);
        usort($past, $recentFirst);
        $featured = $current ? null : array_shift($past);
        if ($byIncorrect) {
            $incorrectFirst = static fn(array $a, array $b): int => $b['review']['incorrect']
                <=> $a['review']['incorrect'] ?: $recentFirst($a, $b);
            usort($current, $incorrectFirst);
            usort($past, $incorrectFirst);
        } else {
            usort($current, $recentFirst);
        }

        return compact('current', 'past', 'featured');
    }

    /**
     * Page distinct, owned bookmarks newest first and resolve only this page's identities.
     *
     * @param array<int,int|float> $bookmarks Bookmark timestamps keyed by question ID.
     * @param int $page Requested page.
     * @return array{page:int,pages:int,items:list<array<string,mixed>>}
     */
    private function bookmarkPage(array $bookmarks, int $page): array
    {
        $pageSize = 20;
        $pages = max(1, (int)ceil(count($bookmarks) / $pageSize));
        $current = min($page, $pages);
        $items = [];
        if ($bookmarks) {
            ksort($bookmarks, SORT_NUMERIC);
            arsort($bookmarks, SORT_NUMERIC);
            $selected = array_slice($bookmarks, ($current - 1) * $pageSize, $pageSize, true);
            $identities = $this->catalog->bookmarkIdentities(array_keys($selected));
            foreach ($selected as $id => $marked) {
                if (isset($identities[$id])) {
                    $items[] = $identities[$id] + ['marked' => (int)$marked];
                }
            }
        }

        return ['page' => $current, 'pages' => $pages, 'items' => $items];
    }

    /**
     * Count the same candidate sets used by start without opening a new guest session.
     *
     * @param int $exam Selected exam version.
     * @return array<string,int>
     */
    public function reviewSummary(int $exam): array
    {
        $data = $this->store->open(expire: false, scope: ['snapshot' => true]);
        try {
            return $this->withReadSnapshot(fn(): array => array_map(
                'count',
                $this->reviewCandidates($exam, $data ?? [], false),
            ));
        } finally {
            $this->store->abort();
        }
    }

    /**
     * @param int $exam Selected exam version.
     * @param array<string,mixed> $data Owned practice snapshot.
     * @param bool $lock Hold publication state stable through start.
     * @return array<string,list<array{inclusion:int,question:int,version:int}>>
     */
    private function reviewCandidates(int $exam, array $data, bool $lock): array
    {
        $projection = (new EffectiveAnswers($this->catalog))->project($exam, $data, $this->store, $lock);

        return self::reviewSets($projection, $data['bookmarks'] ?? []);
    }

    /**
     * @param Projection $projection Current slots and ordered effective answers.
     * @param array<int,int|float> $bookmarks Owned bookmarks.
     * @return array{incorrect:list<array{inclusion:int,question:int,version:int}>,
     *     unanswered:list<array{inclusion:int,question:int,version:int}>,
     *     bookmarked:list<array{inclusion:int,question:int,version:int}>}
     */
    private static function reviewSets(array $projection, array $bookmarks): array
    {
        $candidates = ['incorrect' => [], 'unanswered' => [],
            'bookmarked' => self::bookmarkedCandidates($projection['questions'], $bookmarks)];
        foreach ($projection['questions'] as $slot) {
            $answers = $projection['answers'][$slot['question']] ?? [];
            if (!$answers) {
                $candidates['unanswered'][] = $slot;
            } elseif (!EffectiveAnswers::latestCorrect($answers)) {
                $candidates['incorrect'][] = $slot;
            }
        }

        return $candidates;
    }

    /**
     * @param int $exam Selected exam version.
     * @param string $mode Valid review mode.
     */
    public function reviewCount(int $exam, string $mode): int
    {
        return $this->reviewSummary($exam)[self::REVIEW_KEYS[$mode]];
    }

    /**
     * @param list<array{inclusion:int,question:int,version:int}> $candidates Public candidates.
     * @param array<int,int|float> $bookmarks Owned bookmark timestamps.
     * @return list<array{inclusion:int,question:int,version:int}>
     */
    private static function bookmarkedCandidates(array $candidates, array $bookmarks): array
    {
        return array_values(array_filter(
            $candidates,
            static fn(array $candidate): bool => isset($bookmarks[$candidate['question']]),
        ));
    }

    /**
     * Save the latest accepted settings for the requested version.
     *
     * @param string $exam Exam version identifier.
     * @param array<string, mixed> $input Submitted operation fields.
     * @param bool $standardOnly Require the current standard version for an SSR settings write.
     * @return void
     */
    public function savePreferences(string $exam, array $input, bool $standardOnly = false): void
    {
        $cert = self::code($input['certification_code'] ?? null);
        $op = self::uuid($input['operation_id'] ?? null);
        $settings = self::settings($input);
        if ($settings['question_count'] === 1) {
            throw new BadRequestException('問題数が無効です。');
        }
        $examRow = $this->catalog->exam($cert, $exam);
        $examId = (int)$examRow['id'];
        if (array_diff($settings['domain_codes'], array_column($this->catalog->domains($examId), 'code'))) {
            throw new BadRequestException('出題分野が無効です。');
        }
        $data = $this->store->open(true, scope: ['operation' => $op, 'write' => true]);
        if ($data === null) {
            throw new NotFoundException('ゲスト学習データが見つかりません。');
        }
        try {
            $hash = $this->fingerprint(['preferences', $examId, $settings]);
            if ($this->receipt($data, $op, $hash) === null) {
                $save = function () use ($standardOnly, $cert, $exam, $examId, $settings, $data, $op, $hash): void {
                    if ($standardOnly) {
                        $this->catalog->requireStandardExam($cert, $exam);
                    }
                    $data['preferences'][$examId] = $settings;
                    $data['operations'][$op] = [$hash, 'preferences'];
                    $this->store->save($data);
                };
                if ($standardOnly) {
                    $this->withPublicationLock($save);
                } else {
                    $save();
                }
            }
        } finally {
            $this->store->abort();
        }
    }

    /**
     * Member snapshots already span the store and catalog. Guests have a separate Session snapshot.
     *
     * @template T
     * @param \Closure():T $read Read-only projection.
     * @return T
     */
    private function withReadSnapshot(Closure $read): mixed
    {
        if ($this->store instanceof MemberStore) {
            return $read();
        }
        $db = $this->catalog->connection();
        if (!$db->inTransaction() && $db->getDriver() instanceof Mysql) {
            $db->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        }

        return $db->transactional($read);
    }

    /**
     * Member writes already have a transaction spanning the persisted snapshot and publication gate.
     *
     * @template T
     * @param \Closure():T $operation Request operation.
     * @return T
     */
    private function withPublicationLock(Closure $operation): mixed
    {
        if ($this->store instanceof MemberStore) {
            return $operation();
        }

        return $this->catalog->connection()->transactional($operation);
    }

    /**
     * Check current publication and optionally lock the publication rows.
     *
     * @param int $exam Exam version identifier.
     * @param array{inclusion:int,version:int} $slot Saved question slot.
     * @param bool $lock Lock.
     * @param bool $starting Require an active inclusion for a new exercise.
     * @return bool
     */
    private function eligible(int $exam, array $slot, bool $lock, bool $starting = false): bool
    {
        $query = $this->catalog->eligibility($exam, $slot, $starting);
        if ($lock && $query->getConnection()->getDriver() instanceof Mysql) {
            $query->epilog('FOR SHARE');
        }

        return $query->first() !== null;
    }

    /**
     * Prepare publication changes for saving on an exercise start replay.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return array{array<string, mixed>, bool}
     */
    private function current(array $session): array
    {
        $before = $session;
        $this->refresh($session, lock: true);
        $changed = $session !== $before;
        if ($changed) {
            $session['revision']++;
        }

        return [$session, $changed];
    }

    /**
     * Apply publication restrictions to the supplied snapshot without saving it.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @param bool $lock Lock.
     * @param array<int,int>|null $visible Publication snapshot for an overview.
     * @return void
     */
    private function refresh(array &$session, bool $lock = false, ?array $visible = null): void
    {
        $visible ??= $this->catalog->visibleVersions($session['exam_id'], array_column(
            array_filter($session['slots'], static fn(array $slot): bool => !$slot['excluded']),
            'inclusion',
        ), $lock);
        $remaining = 0;
        foreach ($session['slots'] as &$slot) {
            if (!$slot['excluded'] && ($visible[$slot['inclusion']] ?? null) !== $slot['version']) {
                $slot['excluded'] = true;
            }
            $remaining += !$slot['excluded'];
        }
        unset($slot);
        if (
            !Progress::terminal($session['status'])
            && (!$remaining || ($session['status'] === 'IN_PROGRESS' && $session['mode'] !== self::MOCK_TEST
                && Progress::next($session) === null))
        ) {
            $this->end($session, 'TERMINATED', 'PUBLICATION_STOPPED');

            return;
        }
        if (!empty($session['slots'][$session['position']]['excluded'])) {
            $next = Progress::next($session);
            if ($next !== null) {
                $session['position'] = $next;
                $session['screen'] = 'question';
            } elseif (!Progress::terminal($session['status'])) {
                $this->end($session, 'TERMINATED', 'PUBLICATION_STOPPED');
            }
        }
    }

    /**
     * Record the end of an exercise.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @param string $status Exercise or response status.
     * @param string $reason Reason.
     * @return void
     */
    private function end(array &$session, string $status, string $reason): void
    {
        $session['status'] = $status;
        $session['reason'] = $reason;
        $session['ended_at'] = time();
    }

    /**
     * Resolve a UUID within the current browser identity.
     *
     * @param array<string, mixed>|null $data Guest data within the current storage lock.
     * @param string $id Exercise UUID.
     * @return array<string, mixed>
     */
    private function owned(?array $data, string $id): array
    {
        $session = $data['sessions'][self::uuid($id)] ?? null;
        if ($session === null) {
            throw new NotFoundException('演習が見つかりません。');
        }

        return $session;
    }

    /**
     * Fingerprint normalized operation arguments.
     *
     * @param list<mixed> $data Guest data within the current storage lock.
     * @return string
     */
    private function fingerprint(array $data): string
    {
        return hash('sha256', serialize($data));
    }

    /**
     * Return a successful operation receipt or reject mismatched content.
     *
     * @param array<string, mixed> $data Guest data within the current storage lock.
     * @param string $id Exercise UUID.
     * @param string $hash Hash.
     * @param bool $strict Use the explicit duplicate conflict for mock-test updates.
     * @return string|null
     */
    private function receipt(array $data, string $id, string $hash, bool $strict = false): ?string
    {
        if (($data['expired_operation'] ?? null) === $id) {
            throw new ConflictException('この操作IDの有効期限が切れました。最新の状態を確認してください。');
        }
        $record = $data['operations'][$id] ?? null;
        $offer = $data['shortage_offers'][$id] ?? null;
        if (($record !== null && $record[0] !== $hash) || ($offer !== null && $offer[0] !== $hash)) {
            $message = '同じ操作IDに異なる内容が指定されました。';
            throw $strict ? new DuplicateConflict($message) : new ConflictException($message);
        }

        return $record[1] ?? null;
    }
}
