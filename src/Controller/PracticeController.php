<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\AnalyticsEvents;
use App\Service\Account\MemberAuthException;
use App\Service\Materials;
use App\Service\Practice\ContentSuspended;
use App\Service\Practice\DuplicateConflict;
use App\Service\Practice\GuestStore;
use App\Service\Practice\Practice;
use App\Service\Practice\PracticeActor;
use App\Service\Practice\PracticeCatalog;
use App\Service\Practice\Progress;
use App\Service\Practice\StandardExamChanged;
use App\Service\Question\QuestionMarkdown;
use App\Service\Question\QuestionMedia;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\HttpException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;
use Cake\Utility\Text;

/**
 * @phpstan-import-type Explanation from \App\Service\Question\ExplanationService
 * @phpstan-import-type Asset from \App\Service\Question\QuestionMedia
 */
final class PracticeController extends AppController
{
    private Practice $practice;
    private PracticeActor $actor;

    /**
     * Configure learner exercise services and response headers.
     *
     * @return void
     */
    public function initialize(): void
    {
        parent::initialize();
        $this->actor = new PracticeActor($this->request, new PracticeCatalog($this->getTableLocator()));
        $this->practice = $this->actor->practice();
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex'));
        $this->set('actor', $this->actor->context());
        $this->set('operationFields', $this->actor->formFields(...));
        $this->set('memberLogoutContext', $this->actor->logoutContext());
    }

    /** Render the current learner’s My Page without writing learning data. */
    public function mypage(): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $selection = $this->dashboardSelection($this->request->getQueryParams());
        $byProgress = isset($selection['sort']);
        $showAll = isset($selection['all']);
        $showBookmarks = $this->request->getQuery('tab') === 'bookmarks';
        $requestedBookmarkPage = $selection['bookmark_page'] ?? 1;
        $this->set(compact('byProgress', 'showAll', 'showBookmarks', 'requestedBookmarkPage'));
        try {
            $this->set('learning', $this->practice->dashboard(
                $byProgress,
                $showBookmarks ? $requestedBookmarkPage : null,
            ));
        } catch (GoneException $exception) {
            $this->set('learningNotice', $exception->getMessage());
        }
        if ($this->actor->logoutContext() !== null) {
            try {
                $this->set('hasGuestHistory', (new GuestStore($this->request))->hasHistory());
            } catch (ServiceUnavailableException) {
                // Guest storage availability does not affect the member overview.
            }
        }
        $this->set('title', 'マイページ');

        return $this->render('mypage');
    }

    /**
     * Normalize the query state shared by My Page navigation and bookmark removal.
     *
     * @param array<string,mixed> $input Query or form data.
     * @return array{sort?:string,all?:string,bookmark_page?:int}
     */
    private function dashboardSelection(array $input): array
    {
        $selection = array_filter([
            'sort' => ($input['sort'] ?? null) === 'progress' ? 'progress' : null,
            'all' => ($input['all'] ?? null) === '1' ? '1' : null,
        ]);
        $page = Practice::number($input['bookmark_page'] ?? 1);
        if ($page > 1) {
            $selection['bookmark_page'] = $page;
        }

        return $selection;
    }

    /**
     * Render the member's current learning statistics for a published exam.
     *
     * @param string $certification Public certification code.
     * @param string $version Public exam version code.
     */
    public function statistics(string $certification, string $version): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $this->actor->requireMember();
        $this->set($this->practice->statistics(Practice::code($certification), Practice::code($version)));
        $this->set(compact('certification', 'version'));

        return $this->render('statistics');
    }

    /** Render the member's own learning history or one stored exercise. */
    public function history(): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $this->actor->requireMember();
        $modes = Practice::MODE_LABELS;
        $states = [
            'IN_PROGRESS' => '進行中', 'PAUSED' => '中断', 'COMPLETED' => '完了', 'TERMINATED' => '途中終了',
        ];
        $this->set(compact('modes', 'states'));

        $session = $this->request->getQuery('session');
        if ($session !== null) {
            $id = Practice::uuid($session);
            $detail = $this->practice->historyDetail($id);
            $media = new QuestionMedia($this->practice->catalog->connection());
            $renderers = [];
            $plainMarkdown = new QuestionMarkdown();
            foreach ($detail['questions'] as $position => $question) {
                $selected = $detail['session']['answers'][$position]['selected'] ?? [];
                $assets = $this->historyMediaAssets($media, $question, $selected);
                $renderers[$position] = $assets
                    ? $this->imageMarkdown("/mypage/history/$id/media/$position/", $assets)
                    : $plainMarkdown;
            }
            $this->set($detail + ['renderers' => $renderers]);

            return $this->render('history_detail');
        }

        $mode = $this->request->getQuery('mode', '');
        if (!is_string($mode) || ($mode !== '' && !isset($modes[$mode]))) {
            throw new BadRequestException('演習種別が無効です。');
        }
        $certification = $this->request->getQuery('certification', '');
        $version = $this->request->getQuery('version', '');
        $filters = [
            'certification' => $certification === '' ? '' : Practice::code($certification),
            'version' => $version === '' ? '' : Practice::code($version),
            'mode' => $mode,
            'page' => Practice::number($this->request->getQuery('page', 1)),
        ];
        $this->set($this->practice->history($filters));
        $this->set(compact('filters'));

        return $this->render('history');
    }

    /**
     * Serve an image from the learner's own visible history slot.
     *
     * @param string $id Exercise UUID.
     * @param string $position One-based exercise position.
     * @param string $code Media reference code.
     * @return \Cake\Http\Response
     */
    public function historyMedia(string $id, string $position, string $code): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $this->actor->requireMember();
        $item = $this->practice->historyMediaQuestion(Practice::uuid($id), Practice::number($position));
        $media = new QuestionMedia($this->practice->catalog->connection());
        $asset = $this->historyMediaAssets($media, $item['question'], $item['selected'])[$code] ?? null;
        if ($asset === null) {
            throw new NotFoundException();
        }

        return $media->respond($this->response, $asset);
    }

    /**
     * @param \App\Service\Question\QuestionMedia $media Media resolver.
     * @param array{version_id:int,body:string,choices:array<int,string>} $question History question.
     * @param list<int> $selected Saved choice IDs.
     * @return array<string,Asset>
     */
    private function historyMediaAssets(QuestionMedia $media, array $question, array $selected): array
    {
        $choices = array_intersect_key($question['choices'], array_fill_keys($selected, true));

        return $media->visible($question['version_id'], [$question['body'], ...array_values($choices)], []);
    }

    /**
     * @param string $prefix Media URL prefix for an already authorized view.
     * @param array<string,Asset> $assets Visible image assets.
     */
    private function imageMarkdown(string $prefix, array $assets): QuestionMarkdown
    {
        $images = [];
        foreach ($assets as $code => $asset) {
            $images[$code] = ['url' => $prefix . $code, 'alt' => (string)$asset['alt_text']];
        }

        return new QuestionMarkdown($images);
    }

    /**
     * Render exercise settings for a published exam version.
     *
     * @return \Cake\Http\Response
     */
    public function setup(): Response
    {
        $this->request->allowMethod(['get', 'head']);
        $cert = $this->request->getQuery('certification_code');
        $version = $this->request->getQuery('exam_version_code');
        if ($cert === null) {
            return $this->response->withLocation('/certifications');
        }
        $cert = Practice::code($cert);
        $expected = $version === null ? null : Practice::code($version);
        $mode = $this->request->getParam('mockScreen')
            ? Practice::MOCK_TEST : $this->request->getQuery('mode', 'PRACTICE');
        if (!in_array($mode, ['PRACTICE', Practice::MOCK_TEST, ...array_keys(Practice::REVIEW_MODES)], true)) {
            throw new BadRequestException('演習モードが無効です。');
        }
        $review = isset(Practice::REVIEW_MODES[$mode]);
        $standardReview = $review && ($expected === null || $this->request->getQuery('standard_review') === '1');
        $standard = !$review || $standardReview;
        $exam = $standard
            ? $this->practice->catalog->standardExam($cert)
            : $this->practice->catalog->exam($cert, Practice::code($expected));
        if ($standard && $expected !== null && $expected !== ($exam['code'] ?? null)) {
            return $this->standardNotice($cert, new StandardExamChanged());
        }
        if ($exam === null) {
            return $this->standardNotice($cert);
        }
        if ($mode === Practice::MOCK_TEST) {
            $this->set([
                'mode' => $mode, 'exam' => $exam, 'cert' => $cert,
                'actor' => $this->actor->forForm($this->request),
                'available' => $exam['test_enabled']
                    ? count($this->practice->catalog->candidates((int)$exam['id'], [], null)) : 0,
            ]);

            return $this->render('mock_setup');
        }
        if (!$review && !$this->practice->catalog->candidates((int)$exam['id'], [], null)) {
            return $this->standardNotice($cert);
        }
        $this->set(compact('mode', 'review', 'standardReview'));
        try {
            $settings = $review ? Practice::settings([]) : $this->practice->preferences((int)$exam['id']);
            if ($review) {
                $this->set('available', $this->practice->reviewCount((int)$exam['id'], $mode));
            }
        } catch (GoneException $exception) {
            $settings = Practice::settings([]);
            $this->set('available', 0);
            $this->set('warning', $exception->getMessage());
        }
        $identityRequest = isset($exception)
            ? $this->request->withCookieParams(array_diff_key(
                $this->request->getCookieParams(),
                [GuestStore::COOKIE => true],
            ))
            : $this->request;
        $this->set([
            'actor' => $this->actor->forForm($identityRequest), 'exam' => $exam, 'cert' => $cert,
            'settings' => $settings,
            'domains' => $review ? [] : $this->practice->catalog->domains((int)$exam['id']),
        ]);

        return $this->render('setup');
    }

    /** Render the personal review dashboard or a qualification scoped by an existing link. */
    public function review(): Response
    {
        $this->request->allowMethod(['get', 'head']);
        if ($this->request->getParam('bookmarkList') === true) {
            return $this->response->withLocation($this->bookmarkListUrl(
                Practice::number($this->request->getQuery('page', 1)),
            ));
        }

        $selection = $this->reviewSelection($this->request->getQueryParams());
        $cert = $selection['certification_code'] ?? null;
        $explicit = $selection['exam_version_code'] ?? null;
        $sort = $this->request->getQuery('sort') === 'incorrect' ? 'incorrect' : '';
        $showAll = $this->request->getQuery('all') === '1';
        $pastPage = $cert === null ? $this->request->getQuery('past_page') : null;
        $pastOpen = $pastPage !== null;
        $pastPage = Practice::number($pastPage ?? 1);
        $this->set(compact('cert', 'sort', 'showAll', 'pastOpen', 'pastPage'));

        try {
            if ($cert === null) {
                $this->set('dashboard', $this->practice->reviewDashboard($sort === 'incorrect'));
            } else {
                $exam = $explicit === null ? $this->practice->catalog->standardExam($cert)
                    : $this->practice->catalog->exam($cert, $explicit);
                if ($exam !== null) {
                    $setup = $explicit === null
                        ? $selection + ['exam_version_code' => $exam['code'], 'standard_review' => '1'] : $selection;
                    $scopedCard = [
                        'certification' => $exam['certification'], 'exam' => $exam['name'], 'setup' => $setup,
                    ];
                    $scopedCard['review'] = $this->practice->reviewSummary((int)$exam['id']);
                }
            }
        } catch (GoneException $exception) {
            $this->set('warning', $exception->getMessage());
        }
        $this->set('scopedCard', $scopedCard ?? null);

        return $this->render('review');
    }

    /** Link legacy bookmark requests to the learner's own My Page tab. */
    private function bookmarkListUrl(int $page): string
    {
        return '/mypage?tab=bookmarks' . ($page > 1 ? '&bookmark_page=' . $page : '') . '#learning-bookmarks';
    }

    /**
     * Validate the qualification and the optional explicit exam used in review navigation.
     *
     * @param array<string,mixed> $input Submitted codes.
     * @return array{certification_code:string,exam_version_code?:string}|array{}
     */
    private function reviewSelection(array $input): array
    {
        if (!isset($input['certification_code']) && !isset($input['exam_version_code'])) {
            return [];
        }

        $selection = ['certification_code' => Practice::code($input['certification_code'] ?? null)];
        if (isset($input['exam_version_code'])) {
            $selection['exam_version_code'] = Practice::code($input['exam_version_code']);
        }

        return $selection;
    }

    /**
     * Render a public question without persisting learning state.
     *
     * @param string $code Public catalog code.
     * @return \Cake\Http\Response
     */
    public function individual(string $code): Response
    {
        $this->request->allowMethod(['get', 'head']);
        [$version, $question] = $this->practice->catalog->individual(Practice::code($code));
        $item = $question->beforeAnswer($question->newOrder(false));
        $media = new QuestionMedia($this->practice->catalog->connection());
        $this->set([
            'question' => $item, 'bookmarked' => $this->practice->isBookmarked($item['id']),
            'actor' => $this->actor->forForm(), 'version' => $version,
            'markdown' => $this->imageMarkdown('/questions/' . rawurlencode($code) . '/media/', $this->visibleMedia(
                $media,
                $item,
                null,
            )),
        ]);

        return $this->render('individual');
    }

    /**
     * Serve a prompt or choice image for the currently public individual question.
     *
     * @param string $code Public question code.
     * @param string $mediaCode Media reference code.
     * @return \Cake\Http\Response
     */
    public function individualMedia(string $code, string $mediaCode): Response
    {
        $this->request->allowMethod(['get', 'head']);
        [, $question] = $this->practice->catalog->individual(Practice::code($code));
        $media = new QuestionMedia($this->practice->catalog->connection());
        $item = $question->beforeAnswer($question->newOrder(false));
        $asset = $this->visibleMedia($media, $item, null)[$mediaCode] ?? null;
        if ($asset === null) {
            throw new NotFoundException();
        }

        return $media->respond($this->response, $asset);
    }

    /**
     * Start an exercise using an SSR form.
     *
     * @return \Cake\Http\Response
     */
    public function start(): Response
    {
        $this->request->allowMethod(['post']);
        $this->actorCheck();
        $input = (array)$this->request->getData();
        $this->actor->authorize('start', $input, $input['operation_context'] ?? null);
        $mode = $input['mode'] ?? null;
        $standard = $mode === Practice::MOCK_TEST
            || ($mode === 'PRACTICE' && !isset($input['repeat_from']) && !isset($input['exclude_from']))
            || (is_string($mode) && isset(Practice::REVIEW_MODES[$mode])
                && ($input['standard_review'] ?? null) === '1');
        try {
            $outcome = $this->practice->start($input, $standard);
        } catch (StandardExamChanged $exception) {
            return $this->standardNotice(Practice::code($input['certification_code']), $exception);
        }
        if (isset($outcome['available'])) {
            $this->set(['input' => $input, 'available' => $outcome['available']]);

            return $this->render('shortage');
        }

        return AnalyticsEvents::success($this->request, $this->response, $this->practice->analyticsEvents)
            ->withStatus(303)->withLocation($this->destination($outcome['session']));
    }

    /** Render the current qualification link when an SSR start cannot proceed. */
    private function standardNotice(string $certification, ?StandardExamChanged $changed = null): Response
    {
        if ($changed !== null) {
            $this->setResponse($this->response->withStatus(409));
        }
        $this->set([
            'qualificationUrl' => '/certifications/' . rawurlencode($certification),
            'message' => $changed?->getMessage() ?? '演習は準備中です。資格詳細をご確認ください。',
        ]);

        return $this->render('standard_notice');
    }

    /**
     * Render the current screen or direct the learner to their saved position.
     *
     * @param string $id Exercise UUID.
     * @return \Cake\Http\Response
     */
    public function show(string $id): Response
    {
        $this->request->allowMethod(['get', 'head']);
        [$session, $bookmarks] = $this->practice->read($id);
        if ($session['screen'] !== 'question' || $session['status'] !== 'IN_PROGRESS') {
            if ($session['status'] !== 'PAUSED') {
                return $this->response->withStatus(303)->withLocation($this->destination($session));
            }
            $this->set('session', $session);

            return $this->memberView($this->render('paused'));
        }

        return $this->memberView($this->questionPage($session, $bookmarks, $session['position'], false));
    }

    /**
     * Display the explanation for a confirmed and visible answer.
     *
     * @param string $id Exercise UUID.
     * @param string $position One-based exercise position.
     * @return \Cake\Http\Response
     */
    public function explanation(string $id, string $position): Response
    {
        $this->request->allowMethod(['get', 'head']);

        $id = Practice::uuid($id);
        $number = Practice::number($position);
        try {
            [$session, $bookmarks] = $this->practice->read($id);
            if (
                $session['reason'] === 'PUBLICATION_STOPPED' && $session['mode'] !== Practice::MOCK_TEST
                && $number === $session['position'] && isset($session['answers'][$number])
                && !$session['slots'][$number]['excluded']
            ) {
                return $this->response->withStatus(303)->withLocation($this->destination($session));
            }

            return $this->memberView($this->questionPage($session, $bookmarks, $number, true));
        } catch (ServiceUnavailableException $exception) {
            $this->setResponse($this->response->withStatus(503));
            $this->set([
                'title' => '解説を表示できません',
                'answerError' => $exception->getMessage(),
                'continueUrl' => $this->request->getPath(),
                'continueLabel' => '解説を再読み込み',
            ]);

            return $this->render('conflict');
        }
    }

    /**
     * Authorize the media again when it is requested, including after the video button is pressed.
     *
     * @param string $id Exercise UUID.
     * @param string $position One-based exercise position.
     * @param string $code Media reference code.
     * @return \Cake\Http\Response
     */
    public function media(string $id, string $position, string $code): Response
    {
        $this->request->allowMethod(['get', 'head']);
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $code)) {
            throw new NotFoundException();
        }
        [$session, , $previousPosition] = $this->practice->read($id, clearExpiredCookie: false);
        [$question, $explanation] = $this->visibleQuestion(
            $session,
            Practice::number($position),
            previousPosition: $previousPosition,
            reviewCompleted: true,
        );
        $media = new QuestionMedia($this->practice->catalog->connection());
        $asset = $this->visibleMedia($media, $question, $explanation)[$code] ?? null;
        if ($asset === null) {
            throw new NotFoundException();
        }

        return $media->respond($this->response, $asset);
    }

    /**
     * @param \App\Service\Question\QuestionMedia $media Media resolver.
     * @param array<string,mixed> $question Public question.
     * @param Explanation|null $explanation Authorized saved explanation.
     * @return array<string,Asset>
     */
    private function visibleMedia(QuestionMedia $media, array $question, ?array $explanation): array
    {
        $public = [$question['body'], ...array_column($question['choices'], 'body')];
        $revealed = $explanation === null ? []
            : [$explanation['explanation'], ...array_column($explanation['choices'], 'explanation')];

        return $media->visible($question['version_id'], $public, $revealed);
    }

    /**
     * Render the final exercise result.
     *
     * @param string $id Exercise UUID.
     * @return \Cake\Http\Response
     */
    public function result(string $id): Response
    {
        $this->request->allowMethod(['get', 'head']);
        [$session] = $this->practice->read($id);
        $result = $this->resultData($session);
        $this->set([
            'session' => $session, 'result' => $result,
            'materials' => $this->resultMaterials($session, $result),
            'materialImageBase' => $this->exerciseUrl($session) . '/result/materials/',
        ]);
        $this->setResponse($this->response->withHeader(
            'Content-Security-Policy',
            "default-src 'self'; object-src 'none'; base-uri 'none'",
        ));
        if ($session['mode'] === Practice::MOCK_TEST) {
            $domains = $this->practice->catalog->domains($session['exam_id']);
            $this->set('domainNames', array_column($domains, 'name', 'code'));

            return $this->memberView($this->render('mock_result'));
        }

        return $this->memberView($this->render('result'));
    }

    /** Serve a result card image only while the owning learner can see that recommendation. */
    public function resultMaterialImage(string $id, string $material): Response
    {
        $this->request->allowMethod(['get', 'head']);
        [$session] = $this->practice->read($id, clearExpiredCookie: false);
        if (($session['mode'] === Practice::MOCK_TEST) !== (bool)$this->request->getParam('mockScreen')) {
            throw new NotFoundException();
        }
        $row = $this->resultMaterials($session, $this->resultData($session))[$material] ?? [];
        if (!isset($row['image_path'], $row['mime_type'])) {
            throw new NotFoundException();
        }

        return $this->response->withFile($row['image_path'])->withType($row['mime_type']);
    }

    /**
     * @param array<string,mixed> $session Authorized exercise with current publication restrictions.
     * @param array<string,mixed> $result Existing result projection.
     * @return array<int,array<string,mixed>>
     */
    private function resultMaterials(array $session, array $result): array
    {
        $mock = $session['mode'] === Practice::MOCK_TEST;
        if (
            $session['status'] !== 'COMPLETED' || $session['reason'] === 'PUBLICATION_STOPPED'
            || $result['denominator'] <= 0 || $result['accuracy'] === null
            // The submitted score stays fixed even after all of its questions are withdrawn.
            || ($mock && (!isset($session['test_result'])
                || !in_array(false, array_column($session['slots'], 'excluded'), true)))
        ) {
            return [];
        }

        return (new Materials($this->practice->catalog->connection()))->forResult(
            (int)$session['exam_id'],
            $mock ? 'S014' : 'S011',
        );
    }

    /**
     * Apply an SSR exercise operation and redirect to the next screen.
     *
     * @param string $id Exercise UUID.
     * @param string $action Requested operation.
     * @return \Cake\Http\Response
     */
    public function action(string $id, string $action): Response
    {
        $this->request->allowMethod(['post']);
        $this->actorCheck();
        $input = (array)$this->request->getData();
        if ($action === 'answer' || $action === 'draft') {
            $input['selected_choice_ids'] = (array)($input['selected_choice_ids'] ?? []);
            $input['confidence'] = ($input['confidence'] ?? '') === '' ? null : $input['confidence'];
        }
        if ($action === 'draft' && ($input['clear_draft'] ?? null) === '1') {
            $input['selected_choice_ids'] = [];
            $input['confidence'] = null;
        }
        try {
            $this->actor->authorize($action, $input, $input['operation_context'] ?? null, $id);
            $session = $this->practice->mutate($id, $action, $input);
        } catch (MemberAuthException $exception) {
            throw $exception;
        } catch (HttpException $exception) {
            if (
                !in_array($action, ['answer', 'draft', 'submit'], true)
                || !in_array($exception->getCode(), [400, 409, 410, 503], true)
            ) {
                throw $exception;
            }
            $this->setResponse($this->response->withStatus($exception->getCode()));
            if (in_array($action, ['draft', 'submit'], true) && $exception->getCode() === 503) {
                $this->set([
                    'answerError' => $exception->getMessage(),
                    'retryUrl' => '/learning/' . Practice::uuid($id) . '/' . $action,
                    'retryFields' => array_intersect_key($input, array_flip([
                        'actor', 'operation_id', 'operation_context', 'revision', 'position',
                        'selected_choice_ids', 'confidence', 'confirmed_unanswered',
                    ])),
                ]);

                return $this->render('mock_retry');
            }
            $this->set(['answerError' => $exception->getMessage(), 'retry' => $input]);
            [$current, $bookmarks] = $this->practice->read($id);
            if (
                $current['screen'] === 'question' && $current['status'] === 'IN_PROGRESS'
                && ($action === 'submit' || $current['position'] === (int)$input['position'])
            ) {
                return $this->questionPage($current, $bookmarks, $current['position'], false);
            }
            $this->set(['continueUrl' => $this->destination($current)]);

            return $this->render('conflict');
        }

        return AnalyticsEvents::success($this->request, $this->response, $this->practice->analyticsEvents)
            ->withStatus(303)->withLocation($action === 'pause' ? '/' : $this->destination($session));
    }

    /**
     * Register or remove a question bookmark from an SSR form.
     *
     * @param string $code Public catalog code.
     * @return \Cake\Http\Response
     */
    public function bookmark(string $code): Response
    {
        $this->request->allowMethod(['post']);
        $this->actorCheck();
        $input = (array)$this->request->getData();
        $code = Practice::code($code);
        $enabled = ($input['enabled'] ?? '') === '1';
        $base = $this->actor->authorize(
            $enabled ? 'register' : 'remove',
            $input,
            $input['operation_context'] ?? null,
            $code,
        );
        $return = $input['return_to'] ?? null;
        if ($return === 'mypage' && !$enabled) {
            $selection = $this->dashboardSelection($input) + ['tab' => 'bookmarks'];
            $this->practice->bookmark($code, false, $input, $base);

            return $this->response->withStatus(303)->withLocation(
                '/mypage?' . http_build_query($selection) . '#learning-bookmarks',
            );
        }
        if ($return === 'bookmarks' && !$enabled) {
            $page = Practice::number($input['page'] ?? 1);
            $this->practice->bookmark($code, false, $input, $base);

            return $this->response->withStatus(303)->withLocation($this->bookmarkListUrl($page));
        }
        if ($return === 'individual') {
            $this->practice->bookmark($code, $enabled, $input, $base);

            return $this->response->withStatus(303)->withLocation('/questions/' . rawurlencode($code));
        }
        $id = Practice::uuid($input['session_id'] ?? null);
        [$session] = $this->practice->read($id);
        $destination = $this->destination($session);
        if ($session['status'] === 'COMPLETED' && isset($input['review_position'])) {
            $position = Practice::number($input['review_position']);
            $slot = $session['slots'][$position] ?? null;
            if (
                $slot !== null && !$slot['excluded']
                && (isset($session['answers'][$position]) || isset($session['test_result']))
                && $slot['question'] === $this->practice->catalog->bookmarkIdentity($code)
            ) {
                $destination = $this->exerciseUrl($session) . '/explanation/' . $position;
            }
        }
        $this->practice->bookmark($code, $enabled, $input, $base);

        return $this->response->withStatus(303)->withLocation($destination);
    }

    /**
     * Save settings submitted by the SSR form.
     *
     * @param string $exam Exam version identifier.
     * @return \Cake\Http\Response
     */
    public function saveSettings(string $exam): Response
    {
        $this->request->allowMethod(['post']);
        $this->actorCheck();
        $input = (array)$this->request->getData();
        $input['operation_id'] = $input['preferences_operation_id'] ?? null;
        $this->actor->authorize('preferences', $input, $input['preferences_operation_context'] ?? null, $exam);
        try {
            $this->practice->savePreferences(Practice::code($exam), $input, standardOnly: true);
        } catch (StandardExamChanged $exception) {
            return $this->standardNotice(Practice::code($input['certification_code']), $exception);
        }

        return $this->response->withStatus(303)->withLocation('/practice/setup?' . http_build_query([
            'certification_code' => $input['certification_code'], 'exam_version_code' => $exam, 'saved' => 1,
        ]));
    }

    /** Issue API21 after checking the actual actor and the target's current visibility or ownership. */
    public function issueOperation(): Response
    {
        if ($this->request->getPath() !== '/api/v1/operation-contexts') {
            throw new NotFoundException();
        }
        $this->request->allowMethod(['post']);
        try {
            $this->actorCheck(true);
            $media = strtolower(trim(explode(';', $this->request->getHeaderLine('Content-Type'), 2)[0]));
            if ($media !== 'application/json') {
                throw new BadRequestException('JSONで操作対象を指定してください。');
            }
            $body = (array)$this->request->getData();
            $operation = $body['operation'] ?? null;
            $input = $body['target'] ?? null;
            if (count($body) !== 2 || !is_string($operation) || !is_array($input) || array_is_list($input)) {
                throw new BadRequestException('操作対象を確認してください。');
            }
            $fields = match ($operation) {
                'start' => ['certification_code', 'exam_version_code', 'mode', 'question_code'],
                'preferences' => ['certification_code', 'exam_version_code'],
                'register', 'remove' => ['question_code'],
                'answer', 'navigate', 'draft' => ['session_id', 'position'],
                'pause', 'resume', 'terminate', 'submit' => ['session_id'],
                default => throw new BadRequestException('操作種別が無効です。'),
            };
            if (array_diff(array_keys($input), $fields)) {
                throw new BadRequestException('操作対象を確認してください。');
            }
            $this->actor->limitIssuance();
            $id = $this->authorizeIssueTarget($operation, $input);

            return $this->json(['data' => $this->actor->issue($operation, $input, $id)], 201);
        } catch (MemberAuthException $exception) {
            throw $exception;
        } catch (HttpException $exception) {
            return $this->learningError($exception);
        }
    }

    /**
     * Resolve only currently visible or owned targets for API issuance.
     *
     * @param string $operation Validated operation.
     * @param array<string,mixed> $input Allowed target fields.
     * @return string|null Target code/UUID when the route identifies a single object.
     */
    private function authorizeIssueTarget(string $operation, array $input): ?string
    {
        if (in_array($operation, ['start', 'preferences'], true)) {
            $cert = Practice::code($input['certification_code'] ?? null);
            $exam = Practice::code($input['exam_version_code'] ?? null);
            $examRow = $this->practice->catalog->exam($cert, $exam);
            if ($operation === 'preferences') {
                return $exam;
            }
            $mode = $input['mode'] ?? null;
            if (
                !in_array(
                    $mode,
                    ['PRACTICE', Practice::MOCK_TEST, 'SINGLE_QUESTION', ...array_keys(Practice::REVIEW_MODES)],
                    true,
                )
                || ($mode === 'SINGLE_QUESTION') !== array_key_exists('question_code', $input)
            ) {
                throw new BadRequestException('演習モードと操作対象を確認してください。');
            }
            if ($mode === Practice::MOCK_TEST && !(bool)$examRow['test_enabled']) {
                throw new ConflictException('この試験版では実力テストを開始できません。');
            }
            if ($mode === 'SINGLE_QUESTION') {
                if (
                    !$this->practice->catalog->candidates(
                        (int)$examRow['id'],
                        [],
                        Practice::code($input['question_code']),
                    )
                ) {
                    throw new NotFoundException();
                }
            }

            return null;
        }
        if (in_array($operation, ['register', 'remove'], true)) {
            $code = Practice::code($input['question_code'] ?? null);
            $question = $this->practice->catalog->bookmarkIdentity($code);
            if ($operation === 'register' || $question === null || !$this->practice->isBookmarked($question)) {
                $this->practice->catalog->individual($code);
            }

            return $code;
        }
        $id = Practice::uuid($input['session_id'] ?? null);
        [$session] = $this->practice->read($id, clearExpiredCookie: false);
        $mock = $session['mode'] === Practice::MOCK_TEST;
        if (($mock && $operation === 'answer') || (!$mock && in_array($operation, ['draft', 'submit'], true))) {
            throw new BadRequestException('演習モードに対応しない操作です。');
        }
        if (in_array($operation, ['answer', 'navigate', 'draft'], true)) {
            $position = $input['position'] ?? null;
            if (!is_int($position) || $position < 1) {
                throw new BadRequestException('出題位置を確認してください。');
            }
            if (!isset($session['slots'][$position])) {
                throw new NotFoundException();
            }
        }

        return $id;
    }

    /**
     * Handle one learning API operation.
     *
     * @param string|null $id Exercise UUID.
     * @param string|null $position One-based exercise position.
     * @return \Cake\Http\Response
     */
    public function api(?string $id = null, ?string $position = null): Response
    {
        $action = $this->request->getParam('apiOperation');
        $methods = [
            'start' => 'post', 'state' => 'get', 'item' => 'get', 'answer' => 'post', 'pause' => 'post',
            'resume' => 'post', 'terminate' => 'post', 'draft' => 'put', 'submit' => 'post',
            'result' => 'get', 'register' => 'put',
            'remove' => 'delete', 'preferences' => 'put', 'reviewSummary' => 'get',
        ];
        if (!isset($methods[$action])) {
            throw new NotFoundException();
        }
        $this->request->allowMethod([$methods[$action]]);
        try {
            $this->actorCheck(true);
            if ($action === 'reviewSummary') {
                $exam = $this->practice->catalog->exam(
                    Practice::code($this->request->getQuery('certification_code')),
                    Practice::code($this->request->getQuery('exam_version_code')),
                );

                return $this->json(['data' => $this->practice->reviewSummary((int)$exam['id'])]);
            }
            $input = $this->apiInput($action);
            if ($action === 'draft') {
                $input['position'] = Practice::number($position);
            }
            $bookmarkBase = $methods[$action] === 'get' ? null
                : $this->actor->authorize($action, $input, $this->request->getHeaderLine('X-Operation-Context'), $id);
            if ($action === 'start') {
                $outcome = $this->practice->start($input);
                if (isset($outcome['available'])) {
                    return $this->apiError(409, 'INSUFFICIENT_QUESTIONS', '出題数を調整してください。', [
                        'available_count' => $outcome['available'],
                    ]);
                }

                return $this->json(['data' => $this->sessionData($outcome['session'])]);
            }
            if (in_array($action, ['register', 'remove', 'preferences'], true)) {
                $code = Practice::code($id);
                if ($action === 'preferences') {
                    $this->practice->savePreferences($code, $input);
                } else {
                    $this->practice->bookmark($code, $action === 'register', $input, $bookmarkBase);
                }

                return $this->json(['data' => ['operation_id' => $input['operation_id'], 'saved' => true]]);
            }
            $id = Practice::uuid($id);
            if ($methods[$action] !== 'get') {
                $session = $this->practice->mutate($id, $action, $input);
                if ($action === 'submit') {
                    return $this->json(['data' => $this->resultData($session)]);
                }
                if ($action !== 'answer') {
                    if ($session['reason'] === 'PUBLICATION_STOPPED' && $action !== 'terminate') {
                        throw new GoneException('演習対象の公開が停止されました。');
                    }

                    return $this->json(['data' => $this->sessionData($session)]);
                }
                $position = Practice::number($input['position'] ?? null);
                $answer = $session['answers'][$position] ?? null;
                if (($answer['id'] ?? null) !== Practice::uuid($input['answer_id'] ?? null)) {
                    throw new ContentSuspended('この問題は公開を停止しました。');
                }
                $slot = $session['slots'][$position] ?? null;
                $explanation = null;
                if ($slot && !$slot['excluded'] && $answer !== null) {
                    $question = $this->practice->catalog->slot($session['exam_id'], $slot);
                    $explanation = $question === null ? null
                        : $this->practice->catalog->explanations->forSavedAnswer($question, $slot['choices'], $answer);
                }

                return $this->json(['data' => [
                    'answer_id' => $input['answer_id'], 'session' => $this->sessionData($session),
                    'explanation' => $this->explanationData($explanation),
                    'excluded' => $explanation === null,
                ]]);
            }
            [$session, $bookmarks, $previousPosition] = $this->practice->read(
                $id,
                clearExpiredCookie: $action !== 'item',
            );
            if ($action === 'item') {
                $position = Practice::number($position);
                [$item, $explanation] = $this->visibleQuestion(
                    $session,
                    $position,
                    previousPosition: $previousPosition,
                );
                $answer = $session['answers'][$position] ?? null;
                $draft = $session['drafts'][$position] ?? null;
                $state = match (true) {
                    $answer !== null => 'ANSWERED',
                    !empty($draft['selected']) => 'DRAFT',
                    default => 'UNANSWERED',
                };

                return $this->json(['data' => ['item' => [
                    'position' => $position, 'question_code' => $item['code'],
                    'question_version' => $item['version_no'], 'body' => $item['body'],
                    'choices' => array_map(static fn(array $choice): array => [
                        'id' => (string)$choice['id'], 'body' => $choice['body'],
                    ], $item['choices']),
                    'question_type' => $item['type'], 'required_selection_count' => $item['required'],
                    'selected_choice_ids' => array_map('strval', $answer['selected'] ?? $draft['selected'] ?? []),
                    'confidence' => $answer['confidence'] ?? $draft['confidence'] ?? null,
                    'bookmarked' => isset($bookmarks[$item['id']]),
                    'item_status' => $state, 'revision' => $session['revision'],
                ] + (isset($item['group']) ? ['group' => $item['group']] : []),
                    'explanation' => $this->explanationData($explanation)]]);
            }

            return $this->json(['data' => $action === 'result'
                ? $this->resultData($session) : $this->sessionData($session)]);
        } catch (MemberAuthException $exception) {
            throw $exception;
        } catch (HttpException $exception) {
            return $this->learningError($exception);
        }
    }

    /** Return the shared learning error contract for update and issuance failures. */
    private function learningError(HttpException $exception): Response
    {
        $code = match ($exception->getCode()) {
            401 => 'AUTH_REQUIRED', 403 => 'ACCESS_DENIED', 404 => 'NOT_FOUND',
            409 => $exception instanceof DuplicateConflict ? 'DUPLICATE_CONFLICT' : 'REVISION_CONFLICT',
            410 => $exception instanceof ContentSuspended ? 'CONTENT_SUSPENDED' : 'SESSION_EXPIRED',
            429 => 'RATE_LIMIT_EXCEEDED', 503 => 'SERVICE_UNAVAILABLE', default => 'INVALID_REQUEST',
        };

        return $this->apiError($exception->getCode(), $code, $exception->getMessage());
    }

    /**
     * Enforce the DEV-008 subset of the API request envelopes.
     *
     * @param string $action Requested API operation.
     * @return array<string, mixed>
     */
    private function apiInput(string $action): array
    {
        $required = match ($action) {
            'start' => ['operation_id', 'certification_code', 'exam_version_code', 'mode', 'question_count'],
            'answer' => ['answer_id', 'position', 'revision', 'selected_choice_ids', 'confidence'],
            'pause', 'resume', 'terminate' => ['operation_id', 'revision'],
            'draft' => ['operation_id', 'revision', 'selected_choice_ids', 'confidence'],
            'submit' => ['operation_id', 'revision', 'confirmed_unanswered'],
            'preferences' => ['operation_id', 'certification_code', 'domain_codes', 'question_count',
                'order', 'shuffle_choices'],
            'register', 'remove' => ['operation_id'],
            default => [],
        };
        $optional = $action === 'start'
            ? ['domain_codes', 'order', 'shuffle_choices', 'question_code', 'accept_adjusted_count']
            : [];
        $input = (array)$this->request->getData();
        $keys = array_keys($input);
        if (array_diff($required, $keys) || array_diff($keys, array_merge($required, $optional))) {
            throw new BadRequestException('リクエスト項目を確認してください。');
        }
        if (array_key_exists('accept_adjusted_count', $input) && !is_bool($input['accept_adjusted_count'])) {
            throw new BadRequestException('件数調整の指定が無効です。');
        }

        if ($action === 'draft' && !is_array($input['selected_choice_ids'])) {
            throw new BadRequestException('選択肢が無効です。');
        }
        if (
            $action === 'start' && $input['mode'] === Practice::MOCK_TEST
            && ((array_key_exists('domain_codes', $input) && $input['domain_codes'] !== [])
                || (array_key_exists('order', $input) && $input['order'] !== 'RANDOM')
                || (array_key_exists('shuffle_choices', $input) && $input['shuffle_choices'] !== true)
                || array_key_exists('question_code', $input))
        ) {
            throw new BadRequestException('実力テストの出題条件が無効です。');
        }
        if ($action === 'submit' && !is_bool($input['confirmed_unanswered'])) {
            throw new BadRequestException('未回答の確認が無効です。');
        }

        return $input;
    }

    /**
     * Render the shared question and explanation screen.
     *
     * @param array<string,mixed> $session Owned exercise with current publication restrictions.
     * @param array<int,int> $bookmarks Learner's bookmarks.
     * @param int $position One-based exercise position.
     * @param bool $explaining Explaining.
     * @return \Cake\Http\Response
     */
    private function questionPage(array $session, array $bookmarks, int $position, bool $explaining): Response
    {
        [$question, $explanation] = $this->visibleQuestion(
            $session,
            $position,
            $explaining,
            reviewCompleted: $explaining,
        );
        if ($explaining && $explanation === null) {
            throw new NotFoundException('回答確定後に解説を確認できます。');
        }
        $media = new QuestionMedia($this->practice->catalog->connection());
        $mediaPrefix = '/practice/' . $session['id'] . '/media/' . $position . '/';
        $images = [];
        $videos = [];
        foreach ($this->visibleMedia($media, $question, $explanation) as $code => $asset) {
            $url = $mediaPrefix . $code;
            if ($asset['media_type'] === 'VIDEO') {
                $videos[$code] = $url;
            } else {
                $images[$code] = ['url' => $url, 'alt' => (string)$asset['alt_text']];
            }
        }
        $frameSource = $videos ? "'self' https://www.youtube-nocookie.com" : "'none'";
        if (AnalyticsEvents::stream() !== '') {
            $frameSource = $videos ? $frameSource : "'self'";
        }
        $this->setResponse($this->response->withHeader(
            'Content-Security-Policy',
            "frame-src $frameSource; object-src 'none'",
        ));
        $this->viewBuilder()->setLayout('exercise');
        $this->set([
            'session' => $session, 'position' => $position, 'question' => $question,
            'explaining' => $explaining, 'explanation' => $explanation,
            'markdown' => new QuestionMarkdown($images, array_map('strval', array_keys($videos))),
            'videos' => array_values($videos),
            'bookmarked' => isset($bookmarks[$question['id']]),
            'navigation' => Progress::navigation($session, $position),
            'exerciseUrl' => $this->exerciseUrl($session),
            'exercise' => ['certification' => $session['certification'], 'version' => $session['exam'],
                'completed' => Progress::state($session)['answered_count'], 'total' => count($session['slots'])],
        ]);

        return $this->render($session['mode'] === Practice::MOCK_TEST && !$explaining ? 'mock_question' : 'question');
    }

    /**
     * Read only the question and explanation currently visible to the learner.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @param int $position One-based exercise position.
     * @param bool $includeExplanation Whether the caller needs a saved explanation.
     * @param int|null $previousPosition Previously accessible position for a direct item or media request.
     * @param bool $reviewCompleted Allow SSR review of earlier confirmed answers in a completed exercise.
     * @return array{array<string,mixed>,Explanation|null}
     */
    private function visibleQuestion(
        array $session,
        int $position,
        bool $includeExplanation = true,
        ?int $previousPosition = null,
        bool $reviewCompleted = false,
    ): array {
        if (
            ($session['mode'] === Practice::MOCK_TEST || $position === $previousPosition)
            && !empty($session['slots'][$position]['excluded'])
        ) {
            throw new ContentSuspended('この問題は公開を停止しました。');
        }

        $mock = $session['mode'] === Practice::MOCK_TEST;
        $answer = $session['answers'][$position] ?? null;
        $completedAnswer = $reviewCompleted && $session['status'] === 'COMPLETED' && $answer !== null;
        if (
            !isset($session['slots'][$position]) || (!$mock && !$completedAnswer && $session['position'] !== $position)
            || $session['status'] === 'TERMINATED'
        ) {
            throw new NotFoundException('現在の出題位置を確認してください。');
        }
        $slot = $session['slots'][$position];
        $item = $slot['excluded'] ? null : $this->practice->catalog->slot($session['exam_id'], $slot);
        if ($item === null) {
            throw new ContentSuspended('この問題は公開を停止しました。');
        }
        if ($session['status'] === 'PAUSED' && $answer === null) {
            throw new ConflictException('演習を再開してください。');
        }

        $explanation = null;
        if ($includeExplanation && (!$mock || isset($session['test_result']))) {
            $service = $this->practice->catalog->explanations;
            $explanation = $mock && $answer === null
                ? $service->forUnansweredTestSlot($item, $slot['choices'], $slot['version'])
                : $service->forSavedAnswer($item, $slot['choices'], $answer);
        }

        return [$item->beforeAnswer($slot['choices']), $explanation];
    }

    /**
     * Resolve the SSR URL for the stored exercise state.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return string
     */
    private function destination(array $session): string
    {
        $url = $this->exerciseUrl($session);
        if ($session['status'] === 'TERMINATED') {
            return $url . '/result';
        }
        if ($session['screen'] === 'explanation' && !$session['slots'][$session['position']]['excluded']) {
            return $url . '/explanation/' . $session['position'];
        }

        return $session['status'] === 'COMPLETED' ? $url . '/result' : $url;
    }

    /** @param array<string,mixed> $session Owned exercise. */
    private function exerciseUrl(array $session): string
    {
        return ($session['mode'] === Practice::MOCK_TEST ? '/mock-test/' : '/practice/') . $session['id'];
    }

    /**
     * Map the stored exercise to the public API session schema.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return array<string, mixed>
     */
    private function sessionData(array $session): array
    {
        return $session['accepted_state'] ?? Progress::state($session);
    }

    /**
     * Check result visibility and calculate the result.
     *
     * @param array<string, mixed> $session Stored exercise snapshot.
     * @return array<string, mixed>
     */
    private function resultData(array $session): array
    {
        if (!Progress::terminal($session['status'])) {
            throw new ConflictException('演習の終了後に結果を確認できます。');
        }

        return Progress::result($session);
    }

    /**
     * Map a visible explanation to the API schema.
     *
     * @param Explanation|null $explanation Explanation.
     * @return array<string, mixed>|null
     */
    private function explanationData(?array $explanation): ?array
    {
        if ($explanation === null) {
            return null;
        }

        return [
            'is_correct' => $explanation['correct'], 'explanation' => $explanation['explanation'],
            'correct_choice_ids' => array_map('strval', array_column(
                array_filter($explanation['choices'], static fn(array $choice): bool => $choice['is_correct']),
                'id',
            )),
            'choice_explanations' => array_map(static fn(array $choice): array => [
                'id' => (string)$choice['id'], 'explanation' => $choice['explanation'],
            ], $explanation['choices']),
            'sources' => $explanation['sources'], 'question_version' => $explanation['version_no'],
            'verified_at' => $explanation['verified_date'],
        ];
    }

    /**
     * Verify that the form or API call belongs to the current browser identity.
     *
     * @param bool $api Api.
     * @return void
     */
    private function actorCheck(bool $api = false): void
    {
        $provided = $api ? $this->request->getHeaderLine('X-Actor-Context') : $this->request->getData('actor');
        if (
            !is_string($provided) || !hash_equals(
                $this->actor->context(),
                $provided,
            )
        ) {
            throw new ForbiddenException('学習する利用者が変わりました。画面を開き直してください。');
        }
    }

    /** Touch idle time only after producing an authorized exercise page. */
    private function memberView(Response $response): Response
    {
        if ($response->getStatusCode() === 200) {
            $this->actor->recordView();
        }

        return $response;
    }

    /**
     * Serialize a JSON response without using a shared cache.
     *
     * @param array<string, mixed> $payload API response body.
     * @param int $status Exercise or response status.
     * @return \Cake\Http\Response
     */
    private function json(array $payload, int $status = 200): Response
    {
        $response = $status === 200
            ? AnalyticsEvents::success($this->request, $this->response, $this->practice->analyticsEvents)
            : $this->response;

        return $response->withType('json')->withStatus($status)
            ->withStringBody(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Render the API error envelope.
     *
     * @param int $status Exercise or response status.
     * @param string $code Public catalog code.
     * @param string $message Message.
     * @param array<string, mixed> $details Details.
     * @return \Cake\Http\Response
     */
    private function apiError(int $status, string $code, string $message, array $details = []): Response
    {
        return $this->json(['error' => [
            'code' => $code, 'message' => $message, 'details' => (object)$details, 'request_id' => Text::uuid(),
        ]], $status);
    }
}
