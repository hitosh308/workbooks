<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\MemberSessions;
use App\Service\Admin\PresentationInput;
use App\Service\CertificationCatalog;
use App\Service\CertificationPresentation;
use App\Service\ExamSchedule;
use App\Service\Materials;
use App\Service\Practice\GuestStore;
use App\Service\Practice\PracticeActor;
use App\Service\Practice\PracticeCatalog;
use App\Service\PublicQuestions;
use App\Service\SearchText;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;
use Cake\Routing\Router;
use DateTimeImmutable;
use SimpleXMLElement;

final class CatalogController extends AppController
{
    private const CATEGORY_SELECTION_LIMIT = 50;

    /** Advertise the sitemap, leaving private routes protected by their own authorization. */
    public function robots(): Response
    {
        if (getenv('APP_ENV') === 'staging') {
            return $this->response->withType('text')->withStringBody("User-agent: *\nDisallow: /\n");
        }
        $body = "User-agent: *\nAllow: /\nDisallow: /api/\nDisallow: /admin/\n"
            . 'Sitemap: ' . Router::url('/sitemap.xml', true) . "\n";

        return $this->response->withType('text')->withStringBody($body);
    }

    /** List canonical public discovery URLs, independent of request parameters. */
    public function sitemap(): Response
    {
        if (getenv('APP_ENV') === 'staging') {
            throw new NotFoundException();
        }
        $catalog = new CertificationCatalog($this->getTableLocator());
        $urls = ['/', '/certifications'];
        foreach ($catalog->listing('', [])->all() as $row) {
            $urls[] = '/certifications/' . rawurlencode($row['code']);
        }
        $xml = new SimpleXMLElement('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>');
        foreach ($urls as $path) {
            $xml->addChild('url')->addChild('loc', htmlspecialchars(Router::url($path, true), ENT_XML1));
        }

        return $this->response->withType('xml')->withStringBody((string)$xml->asXML());
    }

    /** Recheck the public placement and image rights before serving the private file. */
    public function materialImage(string $exam, string $material): Response
    {
        $surface = $this->request->getQuery('surface');
        if ($surface !== null && !in_array($surface, Materials::DETAIL_SCREENS, true)) {
            throw new NotFoundException();
        }
        $materials = new Materials($this->fetchTable('Categories')->getConnection());
        foreach ($surface === null ? Materials::DETAIL_SCREENS : [$surface] as $screen) {
            $row = $materials->forPlacement((int)$exam, $screen, (int)$material)[(int)$material] ?? [];
            if (isset($row['image_path'], $row['mime_type'])) {
                return $this->response->withFile($row['image_path'])->withType($row['mime_type'])
                    ->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff');
            }
        }

        throw new NotFoundException();
    }

    /**
     * Render the catalog home page.
     *
     * @return \Cake\Http\Response
     */
    public function home(): Response
    {
        return $this->listing('資格を探す', '/', home: true);
    }

    /**
     * List published certifications.
     *
     * @return \Cake\Http\Response
     */
    public function index(): Response
    {
        return $this->listing('資格一覧', '/certifications');
    }

    /**
     * Render the filtered search results.
     *
     * @return \Cake\Http\Response
     */
    public function search(): Response
    {
        return $this->listing('資格検索結果', '/certifications/search', search: true);
    }

    /**
     * List certifications in a category and its descendants.
     *
     * @param string $code Stable code.
     * @return \Cake\Http\Response
     */
    public function category(string $code): Response
    {
        return $this->listing('分野', '/categories/' . rawurlencode($code), $code);
    }

    /**
     * Show a certification and its selectable versions.
     *
     * @param string $code Stable code.
     * @return \Cake\Http\Response
     */
    public function detail(string $code): Response
    {
        return $this->show($code, null);
    }

    /**
     * Show the selected exam version.
     *
     * @param string $code Stable code.
     * @param string $version Exam version code.
     * @return \Cake\Http\Response
     */
    public function version(string $code, string $version): Response
    {
        return $this->show($code, $version);
    }

    /**
     * Load and render the current catalog page.
     *
     * @param string $title Page title.
     * @param string $path Path for links.
     * @param string|null $categoryCode Category code.
     * @param bool $search Whether to read search filters.
     * @param bool $home Whether to render the home screen.
     * @return \Cake\Http\Response
     */
    private function listing(
        string $title,
        string $path,
        ?string $categoryCode = null,
        bool $search = false,
        bool $home = false,
    ): Response {
        $catalog = new CertificationCatalog($this->getTableLocator());
        if (
            $home && ($this->request->getCookie(GuestStore::COOKIE)
                || $this->request->getCookie(MemberSessions::COOKIE))
        ) {
            $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('X-Robots-Tag', 'noindex'));
            $actor = new PracticeActor($this->request, new PracticeCatalog($this->getTableLocator()));
            $this->set('operationFields', $actor->formFields(...));
            $practice = $actor->practice();
            try {
                $this->set('learning', $practice->overview());
            } catch (GoneException $exception) {
                $this->set('learningNotice', $exception->getMessage());
            }
            $this->set('actor', $actor->context());
        }
        $categories = $catalog->categories();
        $categoryByCode = array_column($categories, null, 'code');
        $category = $categoryCode === null ? null : $categoryByCode[$categoryCode] ?? throw new NotFoundException();
        $qualificationOptions = PresentationInput::CATEGORIES + [CertificationCatalog::UNKNOWN => '未確認'];
        $difficultyOptions = CertificationCatalog::DIFFICULTIES + [CertificationCatalog::UNKNOWN => '未確認'];
        $categoryCodes = $categoryCode === null ? [] : [$categoryCode];
        $qualifications = $difficulties = [];
        $legacyCategory = '';
        if ($search) {
            $this->validateSearchQuery();
            if (is_array($this->request->getQuery('category'))) {
                $categoryCodes = $this->searchSelections('category', $categoryByCode, self::CATEGORY_SELECTION_LIMIT);
            } else {
                $legacyCategory = $this->queryString('category', 64);
                if ($legacyCategory !== '') {
                    if (!isset($categoryByCode[$legacyCategory])) {
                        throw new NotFoundException();
                    }
                    $categoryCodes = [$legacyCategory];
                }
            }
            $qualifications = $this->searchSelections(
                'qualification',
                $qualificationOptions,
                count($qualificationOptions),
            );
            $difficulties = $this->searchSelections('difficulty', $difficultyOptions, count($difficultyOptions));
        }

        $breadcrumbs = $home ? [] : [['label' => 'ホーム', 'url' => '/']];
        if ($category) {
            $title = $category['name'];
            $ancestor = $category['parent_id'];
            $seen = [$category['id'] => true];
            $parents = [];
            while (isset($categories[$ancestor]) && !isset($seen[$ancestor])) {
                $parent = $categories[$ancestor];
                $parents[] = ['label' => $parent['name'], 'url' => '/categories/' . rawurlencode($parent['code'])];
                $seen[$ancestor] = true;
                $ancestor = $parent['parent_id'];
            }
            array_push($breadcrumbs, ...array_reverse($parents));
        }
        if (!$home) {
            $breadcrumbs[] = ['label' => $title];
        }

        $keyword = $search ? SearchText::normalize($this->queryString('q', 255)) : '';
        $categoryIds = [];
        foreach ($categoryCodes as $code) {
            foreach (CertificationCatalog::descendants($categories, $categoryByCode[$code]['id']) as $id) {
                $categoryIds[$id] = true;
            }
        }
        $filters = [
            'keyword' => $keyword,
            'categoryIds' => array_keys($categoryIds),
            'qualifications' => $qualifications,
            'difficulties' => $difficulties,
        ];
        $query = $catalog->listing(...$filters);
        $total = $home ? 0 : $catalog->listing(...$filters, rank: false)->count();
        $pageText = $home ? '' : $this->queryString('page', 9);
        $page = $pageText === '' ? 1 : filter_var($pageText, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $totalPages = max(1, (int)ceil($total / 20));
        if ($page === false || $page > $totalPages) {
            throw new NotFoundException();
        }

        $items = $query->limit($home ? 6 : 20)->page($page)->all()->toList();
        $ids = array_column($items, 'id');
        $versions = $catalog->versions($ids);
        $standardVersions = array_intersect_key($versions, array_flip(array_column(
            array_filter($items, static fn(array $item): bool => $item['default_exam_version_id'] !== null),
            'default_exam_version_id',
        )));
        $versionCounts = (new PublicQuestions($this->getTableLocator()))->counts(array_keys($standardVersions));
        $memberships = $catalog->memberships($ids);
        $aliases = $catalog->aliases($ids);
        $params = !$search ? [] : array_filter([
            'q' => $keyword,
            'category' => $legacyCategory !== '' ? $legacyCategory : $categoryCodes,
            'qualification' => $qualifications,
            'difficulty' => $difficulties,
        ], static fn(string|array $value): bool => $value !== '' && $value !== []);
        $this->set(compact(
            'items',
            'categories',
            'memberships',
            'aliases',
            'versions',
            'versionCounts',
            'keyword',
            'categoryCode',
            'categoryCodes',
            'qualificationOptions',
            'difficultyOptions',
            'qualifications',
            'difficulties',
            'total',
            'page',
            'totalPages',
            'home',
        ));
        $this->set('categorySelectionLimit', self::CATEGORY_SELECTION_LIMIT);
        $this->set('previousUrl', $path . '?' . http_build_query($params + ['page' => $page - 1]));
        $this->set('nextUrl', $path . '?' . http_build_query($params + ['page' => $page + 1]));
        $canonical = $page > 1 ? $path . '?page=' . $page : $path;

        return $this->page($title, $canonical, $breadcrumbs, $search || $category !== null, 'listing');
    }

    /**
     * Load a certification or one of its versions.
     *
     * @param string $code Stable code.
     * @param string|null $versionCode Requested version code, if present.
     * @return \Cake\Http\Response
     */
    private function show(string $code, ?string $versionCode): Response
    {
        $catalog = new CertificationCatalog($this->getTableLocator());
        $certification = $catalog->certifications()
            ->where(['code' => $code, 'status IN' => ['PUBLISHED', 'SUSPENDED']])->first();
        if ($certification === null) {
            throw new NotFoundException();
        }
        $id = (int)$certification['id'];
        $path = '/certifications/' . rawurlencode($code);
        $versions = $catalog->versions([$id], true);
        $standard = $versions[$certification['default_exam_version_id']] ?? null;
        if ($standard && $standard['status'] !== 'PUBLISHED') {
            $standard = null;
        }
        $version = null;
        if ($versionCode !== null) {
            foreach ($versions as $candidate) {
                if ($candidate['code'] === $versionCode) {
                    $version = $candidate;
                    break;
                }
            }
            if ($version === null) {
                throw new NotFoundException();
            }
        }

        $breadcrumbs = [['label' => 'ホーム', 'url' => '/'], ['label' => '資格一覧', 'url' => '/certifications']];
        $breadcrumbs[] = ['label' => $certification['name']] + ($version ? ['url' => $path] : []);
        if ($version) {
            $breadcrumbs[] = ['label' => $version['name']];
        }

        $categoryIds = $catalog->memberships([$id])[$id] ?? [];
        $categories = array_intersect_key($catalog->categories(), array_flip($categoryIds));
        $related = [];
        if ($categories && $certification['status'] === 'PUBLISHED') {
            $related = $catalog->listing('', array_keys($categories))
                ->where(['Certifications.id !=' => $id])->limit(5)->all()->toList();
        }

        $aliases = $catalog->aliases([$id])[$id] ?? [];
        $this->set(compact(
            'certification',
            'version',
            'versions',
            'standard',
            'categories',
            'related',
            'aliases',
            'path',
        ));
        $this->setResponse($this->response->withHeader('Cache-Control', 'private, no-store'));
        $selected = $version ?? $standard;
        $db = $this->fetchTable('Categories')->getConnection();
        $presentation = new CertificationPresentation($db);
        if ($certification['status'] === 'PUBLISHED' && ($selected['status'] ?? null) !== 'SUSPENDED') {
            $this->set('profile', $presentation->profile($id));
        }
        if ($certification['status'] === 'PUBLISHED' && ($selected['status'] ?? null) === 'PUBLISHED') {
            $practiceActor = new PracticeActor($this->request, new PracticeCatalog($this->getTableLocator()));
            $examId = (int)$selected['id'];
            $learning = $practiceActor->practice()->overview(bounded: true, exam: $examId);
            $scheduleAsOf = new DateTimeImmutable();
            $this->set([
                'metrics' => $presentation->metrics($examId),
                'schedule' => $presentation->schedule($examId, $scheduleAsOf),
                'scheduleAsOf' => ExamSchedule::milliseconds($scheduleAsOf),
                'materials' => (new Materials($db))->forPlacement($examId, $version ? 'S006' : 'S005'),
            ]);
            $statistics = $learning['statistics'][$examId];
            $this->set([
                'examLearning' => $learning,
                'statistics' => $statistics,
                'domains' => $learning['domains'],
                'actor' => $statistics['progress']['total'] > 0 ? $practiceActor->forForm() : null,
                'operationFields' => $practiceActor->formFields(...),
            ]);
            if ($learning['sessions'] || $statistics['answers'] || $statistics['review']['bookmarked']) {
                $this->setResponse($this->response->withHeader('X-Robots-Tag', 'noindex'));
            }
        }
        $title = $certification['name'] . ($version ? ' ' . $version['name'] : '');

        return $this->page(
            $title,
            $path . ($version ? '/' . rawurlencode($version['code']) : ''),
            $breadcrumbs,
            $version !== null || $certification['status'] !== 'PUBLISHED',
            'detail',
        );
    }

    /**
     * Validate a scalar UTF-8 query parameter.
     *
     * @param string $key Query parameter name.
     * @param int $limit Maximum length.
     * @return string
     */
    private function queryString(string $key, int $limit): string
    {
        $value = $this->getRequest()->getQuery($key, '');
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
            throw new BadRequestException();
        }

        return $value;
    }

    /** Reject ambiguous or truncated search input before using PHP's parsed values. */
    private function validateSearchQuery(): void
    {
        $pairs = explode('&', $this->request->getUri()->getQuery(), 81);
        if (count($pairs) > 80) {
            throw new BadRequestException('検索条件が多すぎます。');
        }
        $counts = [];
        foreach ($pairs as $pair) {
            $name = ltrim(urldecode(explode('=', $pair, 2)[0]), ' ');
            if (str_contains($name, "\0")) {
                throw new BadRequestException('検索条件を確認してください。');
            }
            if (preg_match('/\A(q|category|qualification|difficulty|page)(?=\[|\z)/', $name, $match)) {
                if (!preg_match('/\A\w+(?:\[(?:0|[1-9][0-9]*)?\])?\z/', $name)) {
                    throw new BadRequestException('検索条件を確認してください。');
                }
                $key = $match[1];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        foreach ($counts as $key => $count) {
            $value = $this->request->getQuery($key);
            if ($value === null || $count !== (is_array($value) ? count($value) : 1)) {
                throw new BadRequestException('検索条件を確認してください。');
            }
        }
    }

    /**
     * Validate only explicit, currently available options. Invalid input must not broaden the search.
     *
     * @param string $key Query parameter name.
     * @param array<int|string, mixed> $options Allowed values keyed by code.
     * @param int $limit Maximum number of choices.
     * @return list<string>
     */
    private function searchSelections(string $key, array $options, int $limit): array
    {
        $values = $this->request->getQuery($key, []);
        if (!is_array($values) || !array_is_list($values) || count($values) > $limit) {
            throw new BadRequestException('検索条件を確認してください。');
        }
        foreach ($values as $value) {
            if (!is_string($value) || !array_key_exists($value, $options)) {
                throw new BadRequestException('検索条件を確認してください。');
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Render the catalog layout with its navigation and metadata.
     *
     * @param string $title Page title.
     * @param string $canonical Canonical path.
     * @param list<array{label: string, url?: string}> $breadcrumbs Breadcrumb label and URL pairs.
     * @param bool $noindex Whether to exclude this page from indexing.
     * @param string $template Catalog template name.
     * @return \Cake\Http\Response
     */
    private function page(
        string $title,
        string $canonical,
        array $breadcrumbs,
        bool $noindex,
        string $template,
    ): Response {
        $this->request->allowMethod(['get', 'head']);
        $navigation = [
            ['label' => 'ホーム', 'url' => '/', 'active' => $canonical === '/'],
            ['label' => '資格検索', 'url' => '/certifications', 'active' => $canonical !== '/'],
            ['label' => '復習', 'url' => '/review'],
            ['label' => 'マイページ', 'url' => '/mypage'],
        ];
        $this->set(compact('title', 'canonical', 'breadcrumbs', 'noindex', 'navigation'));

        return $this->render($template);
    }
}
