<?php
use App\Service\Admin\ContentCatalog;

$title = ContentCatalog::SCREENS[$section];
$this->assign('title', $title);
$url = '/admin/' . $section;
$filters = ['q' => $q];
if ($statuses !== []) {
    $filters['status'] = $statuses;
}
$pageUrl = static fn(int $page): string => $url . '?' . http_build_query($filters + ['page' => $page]);
$examPageUrl = static fn(int $page): string => $pageUrl($tree['page']) . '&' .
    http_build_query(['expanded' => $tree['expanded'], 'examPage' => $page]) . '#certification-' . $tree['expanded'];
?>
<h1><?= h($title) ?></h1>
<?= $this->element('admin_content_navigation') ?>
<form method="get" action="<?= h($url) ?>" class="admin-filter admin-status-filter-form">
    <div>
        <label for="q">キーワード</label>
        <input id="q" name="q" value="<?= h($q) ?>" maxlength="200">
    </div>
    <?= $this->element('admin_status_filter', [
        'id' => 'exam-version-status-filter',
        'label' => '試験版ステータス',
        'legend' => '試験版ステータス',
        'options' => ContentCatalog::EXAM_VERSION_STATUSES,
        'statuses' => $statuses,
    ]) ?>
    <div class="d-flex flex-wrap gap-2">
        <?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?>
        <?= $this->element('ui/button', ['label' => 'クリア', 'variant' => 'secondary', 'url' => $url]) ?>
    </div>
</form>
<p class="d-flex flex-wrap gap-2 mb-3">
    <span>該当資格 <strong><?= h($tree['certificationCount']) ?></strong>件<?=
        $tree['filtered'] ? ' / 全 ' . h($tree['totalCertifications']) . '件' : '' ?></span>
    <span>該当試験版 <strong><?= h($tree['examCount']) ?></strong>件<?=
        $tree['filtered'] ? ' / 全 ' . h($tree['totalExams']) . '件' : '' ?></span>
</p>
<?php if (!$tree['certifications']) : ?>
    <p>該当する資格・試験版はありません。</p>
<?php else : ?>
    <ul class="admin-tree" role="list" aria-label="資格一覧">
    <?php foreach ($tree['certifications'] as $certification) : ?>
        <?php
        $id = (int)$certification['id'];
        $toggleId = 'certification-' . $id;
        $panelId = $toggleId . '-exams';
        $open = $id === $tree['expanded'];
        $countLabel = !$tree['filtered']
            ? '試験版 ' . $certification['total_exams'] . '件'
            : '該当 ' . $certification['matching_exams'] . '件 / 全 ' . $certification['total_exams'] . '件';
        ?>
        <li class="admin-tree-branch">
            <form method="get" action="<?= h($url . '#' . $toggleId) ?>" class="admin-tree-toggle-form">
                <input type="hidden" name="q" value="<?= h($q) ?>">
                <?php foreach ($statuses as $status) : ?>
                    <input type="hidden" name="status[]" value="<?= h($status) ?>">
                <?php endforeach; ?>
                <input type="hidden" name="page" value="<?= h($tree['page']) ?>">
                <?= $this->element('admin_tree_toggle', [
                    'toggleId' => $toggleId,
                    'panelId' => $panelId,
                    'open' => $open,
                    'value' => $open ? 0 : $id,
                    'folder' => $certification,
                    'countLabel' => $countLabel,
                ]) ?>
            </form>
            <div id="<?= h($panelId) ?>" class="admin-tree-children"<?= $open ? '' : ' hidden' ?>>
                <?php if ($open && !$tree['exams']) : ?>
                    <p class="mb-0">配下に試験版はありません。</p>
                <?php elseif ($open) : ?>
                    <ul class="admin-tree" role="list" aria-label="<?= h($certification['name'] . 'の試験版') ?>">
                    <?php foreach ($tree['exams'] as $exam) : ?>
                        <li class="admin-tree-leaf">
                            <span class="admin-tree-icon admin-tree-file" aria-hidden="true"></span>
                            <div class="admin-tree-leaf-body">
                                <div class="admin-tree-identity">
                                    <strong><?= h($exam['name']) ?></strong>
                                    <span class="small text-body-secondary"><?= h($exam['code']) ?></span>
                                </div>
                                <div class="admin-tree-meta">
                                    <?= $this->element('admin_status', ['status' => $exam['status']]) ?>
                                    <?php if ($exam['default_exam_version_id'] == $exam['id']) : ?>
                                        <span class="ui-status text-primary-emphasis bg-primary-subtle">標準版</span>
                                    <?php endif; ?>
                                </div>
                                <div class="admin-tree-meta">
                                    <span>有効収録 <?= h($exam['included']) ?>問</span>
                                    <span>演習可能 <?= h($exam['available']) ?>問</span>
                                    <span>実力テスト <?= $exam['test_enabled']
                                        ? '提供（' . (int)$exam['default_test_count'] . '問）' : '停止' ?></span>
                                </div>
                                <?= $this->Html->link(
                                    '詳細を見る',
                                    $url . '?' . http_build_query(['cert' => $exam['cert'], 'id' => $exam['id']]),
                                    ['class' => 'admin-tree-detail', 'aria-label' => $exam['name'] . 'の詳細を見る'],
                                ) ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                    <?= $this->element('ui/pagination', [
                        'label' => '試験版のページ切り替え',
                        'page' => $tree['examPage'],
                        'totalPages' => $tree['examPageCount'],
                        'previousUrl' => $examPageUrl($tree['examPage'] - 1),
                        'nextUrl' => $examPageUrl($tree['examPage'] + 1),
                    ]) ?>
                <?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
    <?= $this->element('ui/pagination', [
        'label' => '資格のページ切り替え',
        'page' => $tree['page'],
        'totalPages' => $tree['pageCount'],
        'previousUrl' => $pageUrl($tree['page'] - 1),
        'nextUrl' => $pageUrl($tree['page'] + 1),
    ]) ?>
<?php endif; ?>
