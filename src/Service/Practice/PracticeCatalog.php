<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\CertificationCatalog;
use App\Service\PublicQuestions;
use App\Service\Question\ExplanationService;
use App\Service\Question\Question;
use App\Service\Question\QuestionReader;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\NotFoundException;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;

final class PracticeCatalog
{
    private PublicQuestions $public;
    private QuestionReader $reader;
    public readonly ExplanationService $explanations;

    /**
     * Use the existing catalog and question services.
     *
     * @param \Cake\ORM\Locator\LocatorInterface $tables Tables.
     */
    public function __construct(private LocatorInterface $tables)
    {
        $this->public = new PublicQuestions($tables);
        $this->reader = new QuestionReader($tables);
        $this->explanations = new ExplanationService($this->connection());
    }

    /**
     * Resolve published qualification and exam-version codes.
     *
     * @param string $certification Certification.
     * @param string $exam Exam version identifier.
     * @return array<string, mixed>
     */
    public function exam(string $certification, string $exam): array
    {
        $row = $this->publishedExams()->where(
            ['ExamVersions.code' => $exam, 'c.code' => $certification],
            ['c.code' => 'string'],
        )->first();
        if ($row === null) {
            throw new NotFoundException('公開中の試験版を選んでください。');
        }

        return $row;
    }

    /**
     * Read the public version designated by the administrator.
     *
     * @return array<string,mixed>|null
     */
    public function standardExam(string $certification): ?array
    {
        return $this->publishedExams()->where(
            ['c.code' => $certification, 'ExamVersions.id = c.default_exam_version_id'],
            ['c.code' => 'string'],
        )->first();
    }

    /**
     * Read the designated public exercise versions for the dashboard in one query.
     *
     * @param list<int> $certifications Qualification IDs.
     * @return array<int,array<string,mixed>> Versions keyed by qualification ID.
     */
    public function standardExams(array $certifications): array
    {
        if (!$certifications) {
            return [];
        }

        $rows = $this->publishedExams()->where([
            'c.id IN' => $certifications, 'ExamVersions.id = c.default_exam_version_id',
        ])->all();
        $exams = [];
        foreach ($rows as $row) {
            $exams[(int)$row['certification_id']] = $row;
        }

        return $exams;
    }

    /**
     * Hold the certification row through session creation, in the same order as the admin update.
     *
     * @return array<string,mixed>
     */
    public function requireStandardExam(string $certification, string $expected): array
    {
        $db = $this->connection();
        $lock = $db->getDriver() instanceof Mysql ? ' FOR SHARE' : '';
        $id = $db->execute(
            "SELECT default_exam_version_id FROM certifications WHERE code = ? AND status = ?$lock",
            [$certification, 'PUBLISHED'],
        )->fetchColumn(0);
        $query = $this->publishedExams()->where([
            'c.code' => $certification, 'ExamVersions.id' => (int)$id, 'ExamVersions.code' => $expected,
        ], ['c.code' => 'string']);
        if ($lock !== '') {
            $query->epilog('FOR SHARE');
        }
        $row = $id ? $query->first() : null;
        if ($row === null) {
            throw new StandardExamChanged();
        }

        return $row;
    }

    /** @return \Cake\ORM\Query\SelectQuery<array<string,mixed>> */
    private function publishedExams(): SelectQuery
    {
        return $this->tables->get('ExamVersions', ['allowFallbackClass' => true])->find()
            ->innerJoin(['c' => 'certifications'], 'c.id = ExamVersions.certification_id')
            ->select(['id', 'name', 'code', 'certification_id', 'certification' => 'c.name',
                'test_enabled', 'default_test_count'])
            ->where(['c.status' => 'PUBLISHED', 'ExamVersions.status' => 'PUBLISHED'])
            ->disableHydration();
    }

    /**
     * Recheck the test setting under the same publication lock as start.
     *
     * @param int $exam Exam version ID.
     */
    public function requireMockEnabled(int $exam): void
    {
        $db = $this->connection();
        $lock = $db->getDriver() instanceof Mysql ? ' FOR SHARE' : '';
        $enabled = $db->execute(
            "SELECT test_enabled FROM exam_versions WHERE id = ?$lock",
            [$exam],
        )->fetchColumn(0);
        if (!(bool)$enabled) {
            throw new ConflictException('この試験版では実力テストを開始できません。');
        }
    }

    /**
     * Read the published domain tree for the exam version.
     *
     * @param int $exam Exam version identifier.
     * @param bool $lock Whether to lock the domain rows.
     * @return array<int, array{id:int,code:string,name:string,parent_id:int|null}>
     */
    public function domains(int $exam, bool $lock = false): array
    {
        $query = $this->tables->get('ExamDomains', ['allowFallbackClass' => true])->find()
            ->select(['id', 'code', 'name', 'parent_id'])
            ->where(['exam_version_id' => $exam, 'status' => 'PUBLISHED'])
            ->orderBy(['sort_order' => 'ASC', 'id' => 'ASC'])->disableHydration();
        if ($lock && $query->getConnection()->getDriver() instanceof Mysql) {
            $query->epilog('FOR SHARE');
        }
        $rows = $query->all();
        $domains = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $domains[$id] = ['id' => $id, 'code' => (string)$row['code'], 'name' => (string)$row['name'],
                'parent_id' => $row['parent_id'] !== null ? (int)$row['parent_id'] : null];
        }

        return $domains;
    }

    /**
     * Find distinct eligible question slots in registered order.
     *
     * @param int $exam Exam version identifier.
     * @param list<string> $codes Codes.
     * @param string|null $question Question.
     * @param bool $lock Hold shared publication locks.
     * @param list<int>|null $questionIds Optional question subset.
     * @return list<array{inclusion:int,question:int,version:int}>
     */
    public function candidates(
        int $exam,
        array $codes,
        ?string $question,
        bool $lock = false,
        ?array $questionIds = null,
    ): array {
        if ($questionIds === []) {
            return [];
        }
        $query = $this->public->forVersions([$exam]);
        if ($questionIds !== null) {
            $query->where(['ExamQuestions.question_id IN' => $questionIds]);
        }
        if ($question !== null) {
            $query->where(['q.code' => $question], ['q.code' => 'string']);
        }
        if ($codes) {
            $domains = $this->domains($exam);
            $byCode = array_column($domains, 'id', 'code');
            $ids = [];
            foreach ($codes as $code) {
                if (!isset($byCode[$code])) {
                    throw new BadRequestException('出題分野が無効です。');
                }
                array_push($ids, ...CertificationCatalog::descendants($domains, (int)$byCode[$code]));
            }
            $mappings = $this->tables->get('ExamQuestionDomains', ['allowFallbackClass' => true])->find()
                ->select(['exam_question_id'])->where(['exam_domain_id IN' => array_values(array_unique($ids))]);
            $query->where(['ExamQuestions.id IN' => $mappings]);
        }

        return $this->collectCandidateSets($query, $lock)[$exam] ?? [];
    }

    /**
     * @param list<int> $exams Published exam IDs.
     * @return array<int,list<array{inclusion:int,question:int,version:int}>>
     */
    public function candidateSets(array $exams): array
    {
        return $exams ? $this->collectCandidateSets($this->public->forVersions($exams), false) : [];
    }

    /**
     * @param \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface> $query Eligible question query.
     * @param bool $lock Hold publication state for a write.
     * @return array<int,list<array{inclusion:int,question:int,version:int}>>
     */
    private function collectCandidateSets(SelectQuery $query, bool $lock): array
    {
        $rows = $query->select([
            'exam' => 'ExamQuestions.exam_version_id', 'inclusion' => 'ExamQuestions.id',
            'question' => 'ExamQuestions.question_id', 'version' => 'ExamQuestions.question_version_id',
        ])->orderBy(['ExamQuestions.sort_order' => 'ASC', 'ExamQuestions.id' => 'ASC']);
        $candidates = [];
        foreach ($this->public->readyRows($rows, $lock) as $row) {
            $questionId = (int)$row['question'];
            $candidates[(int)$row['exam']][$questionId] = [
                'question' => $questionId, 'inclusion' => (int)$row['inclusion'], 'version' => (int)$row['version'],
            ];
        }

        return array_map('array_values', $candidates);
    }

    /**
     * Read domain memberships within the selected exam in one query.
     *
     * @param int $exam Selected exam version.
     * @return list<array{inclusion:int,domain:int}>
     */
    public function domainMemberships(int $exam): array
    {
        $rows = $this->connection()->execute(
            'SELECT m.exam_question_id, m.exam_domain_id FROM exam_questions eq
             JOIN exam_question_domains m ON m.exam_question_id = eq.id
             WHERE eq.exam_version_id = ? AND eq.status = ?',
            [$exam, 'ACTIVE'],
        )->fetchAll('assoc');

        return array_map(static fn(array $row): array => [
            'inclusion' => (int)$row['exam_question_id'], 'domain' => (int)$row['exam_domain_id'],
        ], array_values($rows));
    }

    /**
     * @param list<int> $ids Exam versions represented in the guest snapshot.
     * @return list<array<string,mixed>>
     */
    public function learningExams(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $rows = $this->tables->get('ExamVersions', ['allowFallbackClass' => true])->find()
            ->innerJoin(['c' => 'certifications'], 'c.id = ExamVersions.certification_id')
            ->select(['exam_id' => 'ExamVersions.id', 'exam_code' => 'ExamVersions.code',
                'exam' => 'ExamVersions.name', 'certification_id' => 'c.id',
                'certification_code' => 'c.code', 'certification' => 'c.name'])
            ->where(['ExamVersions.id IN' => $ids, 'ExamVersions.status' => 'PUBLISHED', 'c.status' => 'PUBLISHED'])
            ->orderBy(['c.name' => 'ASC', 'ExamVersions.name' => 'ASC', 'ExamVersions.id' => 'ASC'])
            ->disableHydration()->all()->toList();

        return array_values($rows);
    }

    /**
     * Count bookable questions using the public exercise and explanation eligibility gates.
     *
     * @param list<int> $exams Exam versions displayed to the learner.
     * @param list<int> $questions Owned bookmarked question IDs.
     * @return array<int,int>
     */
    public function availableBookmarkCounts(array $exams, array $questions): array
    {
        if (!$exams || !$questions) {
            return [];
        }

        $rows = $this->public->forVersions($exams)
            ->select([
                'exam' => 'ExamQuestions.exam_version_id',
                'question' => 'ExamQuestions.question_id',
                'version' => 'ExamQuestions.question_version_id',
            ])->where(['ExamQuestions.question_id IN' => $questions]);
        $eligible = [];
        foreach ($this->public->readyRows($rows) as $row) {
            $eligible[(int)$row['exam']][(int)$row['question']] = true;
        }

        return array_map('count', $eligible);
    }

    /**
     * Published qualification choices for the general review entry point.
     *
     * @return list<array<string,mixed>>
     */
    public function reviewCertifications(): array
    {
        $rows = (new CertificationCatalog($this->tables))->certifications()
            ->where(['status' => 'PUBLISHED'])->orderBy(['name' => 'ASC', 'id' => 'ASC'])->all();

        return array_values($rows->toList());
    }

    /**
     * Read identity metadata for a page of bookmarks without selecting question content.
     *
     * @param list<int> $ids Bookmarked question IDs.
     * @param int|null $exam Selected exam version.
     * @return array<int,array<string,mixed>>
     */
    public function bookmarkIdentities(array $ids, ?int $exam): array
    {
        if (!$ids) {
            return [];
        }
        $rows = $this->tables->get('Questions', ['allowFallbackClass' => true])->find()
            ->innerJoin(['c' => 'certifications'], 'c.id = Questions.certification_id')
            ->select(['id', 'code', 'status', 'certification' => 'c.name', 'certification_status' => 'c.status'])
            ->where(['Questions.id IN' => $ids]);
        $memberships = [];
        if ($exam !== null) {
            $query = $this->tables->get('ExamQuestions', ['allowFallbackClass' => true])->find()
                ->select(['question_id'])->where(['exam_version_id' => $exam, 'question_id IN' => $ids]);
            $memberships = array_fill_keys($query->disableHydration()->all()->extract('question_id')->toList(), true);
        }
        $identities = [];
        foreach ($rows->disableHydration()->all() as $row) {
            $id = (int)$row['id'];
            $identities[$id] = $row + ['included' => isset($memberships[$id])];
        }

        return $identities;
    }

    /**
     * Find a question ID for bookmark removal, including restricted questions.
     *
     * @param string $code Public question identifier.
     */
    public function bookmarkIdentity(string $code): ?int
    {
        $row = $this->tables->get('Questions', ['allowFallbackClass' => true])->find()
            ->select(['id'])->where(['code' => $code])->disableHydration()->first();

        return $row === null ? null : (int)$row['id'];
    }

    /**
     * Read plain prompt excerpts only for currently eligible bookmark rows.
     *
     * @param int $exam Selected exam version.
     * @param array<int,int> $versions Eligible version IDs keyed by question ID.
     * @return array<int,string>
     */
    public function bookmarkPrompts(int $exam, array $versions): array
    {
        if (!$versions) {
            return [];
        }
        $query = $this->public->forVersions([$exam])->select([
            'question' => 'q.id', 'version' => 'qv.id', 'body' => 'qv.body',
        ])->where(['qv.id IN' => array_values($versions)]);
        $prompts = [];
        foreach ($this->public->readyRows($query) as $row) {
            $id = (int)$row['question'];
            if (($versions[$id] ?? null) === (int)$row['version']) {
                $prompts[$id] = mb_strimwidth((string)$row['body'], 0, 160, '…');
            }
        }

        return $prompts;
    }

    /**
     * Read excerpts using the same public question version as the individual screen.
     *
     * @param list<int> $ids Bookmarked question IDs on the current page.
     * @return array<int,string>
     */
    public function individualBookmarkPrompts(array $ids): array
    {
        $versions = [];
        foreach ($this->individualRows($ids) as $row) {
            $versions[(int)$row['question']] ??= (int)$row['version'];
        }
        if (!$versions) {
            return [];
        }
        $rows = $this->tables->get('QuestionVersions', ['allowFallbackClass' => true])->find()
            ->select(['question_id', 'body'])->where(['id IN' => array_values($versions)])
            ->disableHydration();
        $prompts = [];
        foreach ($rows as $row) {
            $prompts[(int)$row['question_id']] = mb_strimwidth((string)$row['body'], 0, 160, '…');
        }

        return $prompts;
    }

    /**
     * Resolve a public question, preferring the standard exam version.
     *
     * @param string $code Public catalog code.
     * @return array{array<string, mixed>, \App\Service\Question\Question}
     */
    public function individual(string $code): array
    {
        $id = $this->bookmarkIdentity($code);
        foreach ($this->individualRows($id === null ? [] : [$id]) as $version) {
            $question = $this->reader->forNewExercise((int)$version['id'], $code, (int)$version['version']);
            if ($question !== null) {
                return [array_intersect_key($version, array_flip(['id', 'code', 'certification_code'])), $question];
            }
        }

        throw new NotFoundException('公開中の問題が見つかりません。');
    }

    /**
     * Order eligible inclusions by standard exam first, then most recent exam.
     *
     * @param list<int> $ids Question IDs.
     * @return list<array<string,mixed>>
     */
    private function individualRows(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = $this->public->forQuestions($ids)->select([
            'id' => 'ev.id', 'code' => 'ev.code', 'certification_code' => 'c.code',
            'question' => 'q.id', 'version' => 'qv.id',
        ]);
        $rows->orderByDesc($rows->newExpr('ev.id = c.default_exam_version_id'))
            ->orderByDesc('ev.valid_from')->orderByDesc('ev.id');

        return $this->public->readyRows($rows);
    }

    /**
     * Load the exact question version held in an exercise slot.
     *
     * @param int $exam Exam version identifier.
     * @param array{inclusion:int,version:int} $slot Saved question slot.
     * @param bool $lock Use a current read under the publication transaction.
     * @return \App\Service\Question\Question|null
     */
    public function slot(int $exam, array $slot, bool $lock = false): ?Question
    {
        return $this->reader->forStartedSlot($exam, (int)$slot['inclusion'], (int)$slot['version'], $lock);
    }

    /**
     * Build the publication query for the saved slot.
     *
     * @param int $exam Exam version identifier.
     * @param array{inclusion:int,version:int} $slot Saved question slot.
     * @return \Cake\ORM\Query\SelectQuery<\Cake\Datasource\EntityInterface>
     */
    public function eligibility(int $exam, array $slot): SelectQuery
    {
        return $this->public->forStartedSlot($exam, (int)$slot['inclusion'], (int)$slot['version'])
            ->select(['id' => 'ExamQuestions.id']);
    }

    /**
     * Resolve visible pinned versions, optionally taking MySQL read locks until commit.
     *
     * @param int $exam Exam version identifier.
     * @param list<int> $inclusions Saved inclusion IDs.
     * @param bool $lock Whether to take MySQL shared locks.
     * @return array<int, int>
     */
    public function visibleVersions(int $exam, array $inclusions, bool $lock): array
    {
        return $this->visibleVersionsForExams([$exam], $inclusions, $lock)[$exam] ?? [];
    }

    /**
     * @param list<int> $exams Saved exam version IDs.
     * @param list<int> $inclusions Saved inclusion IDs.
     * @param bool $lock Whether to take shared locks.
     * @return array<int,array<int,int>>
     */
    public function visibleVersionsForExams(array $exams, array $inclusions, bool $lock = false): array
    {
        if (!$inclusions) {
            return [];
        }
        $query = $this->public->forStartedExams($exams, $inclusions)
            ->select(['id', 'question_version_id', 'exam_version_id'])
            ->orderByAsc('ExamQuestions.id');
        if ($lock && $query->getConnection()->getDriver() instanceof Mysql) {
            $query->epilog('FOR SHARE');
        }
        $versions = [];
        foreach ($query->disableHydration()->all() as $row) {
            $versions[(int)$row['exam_version_id']][(int)$row['id']] = (int)$row['question_version_id'];
        }

        return $versions;
    }

    /**
     * Batch-read prompts and choices for visible pinned versions owned by the learner.
     *
     * @param int $exam Stored exam ID.
     * @param array<int,array<string,mixed>> $slots Stored slots keyed by position.
     * @param array<int,int> $visible Visible version for each inclusion.
     * @return array<int,array{body:string,choices:array<int,string>}>
     */
    public function historyQuestions(int $exam, array $slots, array $visible): array
    {
        $pinned = [];
        foreach ($slots as $position => $slot) {
            if (($visible[$slot['inclusion']] ?? null) === $slot['version']) {
                $pinned[$slot['inclusion']] = $position;
            }
        }
        if (!$pinned) {
            return [];
        }

        $query = $this->public->forStartedSlots($exam, array_keys($pinned))->select([
            'inclusion' => 'ExamQuestions.id', 'version' => 'qv.id', 'body' => 'qv.body',
        ]);
        $rows = $this->public->readyRows($query);
        if (!$rows) {
            return [];
        }

        $choices = [];
        $rowsByVersion = array_values(array_unique(array_column($rows, 'version')));
        $choiceRows = $this->tables->get('QuestionChoices', ['allowFallbackClass' => true])->find()
            ->select(['id', 'question_version_id', 'body'])
            ->where(['question_version_id IN' => $rowsByVersion])->disableHydration()->all();
        foreach ($choiceRows as $choice) {
            $choices[(int)$choice['question_version_id']][(int)$choice['id']] = (string)$choice['body'];
        }

        $questions = [];
        foreach ($rows as $row) {
            $questions[$pinned[(int)$row['inclusion']]] = [
                'body' => (string)$row['body'], 'choices' => $choices[(int)$row['version']] ?? [],
            ];
        }

        return $questions;
    }

    /**
     * Resolve each fixed inclusion's current domains at submission, folding descendants into parents.
     *
     * @param array<string,mixed> $session Exercise being submitted.
     * @return array<int,array{code:string,counts:array<string,int>}>
     */
    public function testDomainResults(array $session): array
    {
        $db = $this->connection();
        $lock = $db->getDriver() instanceof Mysql ? ' FOR SHARE' : '';
        $domains = $this->domains($session['exam_id'], lock: true);
        $positions = array_column($session['slots'], 'inclusion');
        $positionByInclusion = [];
        foreach ($session['slots'] as $position => $slot) {
            $positionByInclusion[$slot['inclusion']] = $position;
        }
        $marks = implode(',', array_fill(0, count($positions), '?'));
        $rows = $db->execute(
            "SELECT exam_question_id, exam_domain_id FROM exam_question_domains
             WHERE exam_question_id IN ($marks) ORDER BY exam_question_id, exam_domain_id$lock",
            $positions,
        )->fetchAll('assoc');
        $assigned = [];
        foreach ($rows as $row) {
            $position = $positionByInclusion[$row['exam_question_id']];
            $domain = (int)$row['exam_domain_id'];
            while (isset($domains[$domain]) && !isset($assigned[$domain][$position])) {
                $assigned[$domain][$position] = $session['slots'][$position];
                $domain = $domains[$domain]['parent_id'];
            }
        }
        $results = [];
        foreach ($domains as $id => $domain) {
            $results[$id] = [
                'code' => $domain['code'],
                'counts' => MockTestResult::counts($assigned[$id] ?? [], $session['answers']),
            ];
        }

        return $results;
    }

    /**
     * Use the catalog connection for publication locking.
     *
     * @return \Cake\Database\Connection
     */
    public function connection(): Connection
    {
        return $this->tables->get('ExamQuestions', ['allowFallbackClass' => true])->getConnection();
    }
}
