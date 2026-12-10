<?php
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\QuestionTree;

$title = ContentCatalog::SCREENS[$section];
$this->assign('title', $title);
$this->Html->script('admin-question-filter', ['block' => true, 'defer' => true]);
$url = '/admin/questions';
$filters = ['q' => $q];
if ($statuses !== []) {
    $filters['status'] = $statuses;
}
$link = static fn(array $state, string $anchor = ''): string =>
    $url . '?' . http_build_query($filters + $state) . $anchor;
$countLabel = static function (array $row) use ($tree): string {
    if ($tree['filtered']) {
        return '該当 ' . $row['matching_questions'] . '問 / 全 ' . $row['total_questions'] . '問';
    }

    return '問題 ' . $row['total_questions'] . '問';
};
$certState = ['page' => $tree['page'], 'expanded' => $tree['expanded']];
$examState = $certState + ['examPage' => $tree['examPage'], 'exam' => $tree['expandedExam']];
$pagination = fn(string $label, string $pageKey, array $state, string $anchor = ''): string =>
    $this->element('ui/pagination', [
        'label' => $label . 'のページ切り替え',
        'page' => $tree[$pageKey],
        'totalPages' => $tree[$pageKey . 'Count'],
        'previousUrl' => $link([$pageKey => $tree[$pageKey] - 1] + $state, $anchor),
        'nextUrl' => $link([$pageKey => $tree[$pageKey] + 1] + $state, $anchor),
    ]);
?>
<h1><?= h($title) ?></h1>
<?= $this->element('admin_content_navigation') ?>
<form method="get" action="<?= h($url) ?>" class="admin-filter admin-question-filter">
    <div>
        <label for="q">キーワード</label>
        <input id="q" name="q" value="<?= h($q) ?>" maxlength="200">
    </div>
    <details class="admin-question-status" id="question-status-filter">
        <summary class="btn btn-outline-secondary">
            問題版ステータス <span data-status-summary><?= $statuses === [] ? 'すべて' : count($statuses) . '件選択' ?></span>
        </summary>
        <fieldset class="admin-question-status-options">
            <legend class="visually-hidden">最新版のステータス</legend>
            <div class="d-flex flex-wrap gap-2" data-status-actions hidden>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-status-all>すべて選択</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-status-clear>絞り込み解除</button>
            </div>
            <?php foreach (QuestionTree::STATUSES as $status) : ?>
            <label class="admin-question-status-option">
                <input type="checkbox" name="status[]" value="<?= h($status) ?>" class="form-check-input"
                    <?= $statuses === [] || in_array($status, $statuses, true) ? 'checked' : '' ?>>
                <?= $this->element('admin_status', ['status' => $status]) ?>
            </label>
            <?php endforeach; ?>
        </fieldset>
    </details>
    <div class="d-flex flex-wrap gap-2">
        <?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?>
        <?= $this->element('ui/button', ['label' => 'クリア', 'variant' => 'secondary', 'url' => $url]) ?>
    </div>
</form>
<p class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach (['certifications' => ['資格', '件'], 'exams' => ['試験版', '件'], 'questions' => ['問題', '問']] as $key => [$label, $unit]) : ?>
        <span>該当<?= h($label) ?> <strong><?= h($tree['totals']['matching_' . $key]) ?></strong><?= h($unit) ?><?=
            $tree['filtered'] ? ' / 全 ' . h($tree['totals']['total_' . $key]) . h($unit) : '' ?></span>
    <?php endforeach; ?>
</p>
<?php if (!$tree['certifications']) : ?>
    <p>該当する問題はありません。</p>
<?php else : ?>
    <?php foreach (['certification' => ['page' => $tree['page']], 'exam' => $certState + ['examPage' => $tree['examPage']]] as $level => $state) : ?>
        <?php if ($level === 'exam' && $tree['expanded'] === null) {
            continue;
        } ?>
        <form method="get" action="<?= h($url) ?>" id="question-<?= h($level) ?>-toggle" hidden>
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <?php foreach ($statuses as $status) : ?>
                <input type="hidden" name="status[]" value="<?= h($status) ?>">
            <?php endforeach; ?>
            <?php foreach ($state as $name => $value) : ?>
                <input type="hidden" name="<?= h($name) ?>" value="<?= h($value) ?>">
            <?php endforeach; ?>
        </form>
    <?php endforeach; ?>
    <ul class="admin-tree admin-question-tree" role="list" aria-label="資格一覧">
    <?php foreach ($tree['certifications'] as $certification) : ?>
        <?php
        $id = (int)$certification['id'];
        $toggleId = 'certification-' . $id;
        $panelId = $toggleId . '-exams';
        $open = $id === $tree['expanded'];
        ?>
        <li class="admin-tree-branch">
            <?= $this->element('admin_tree_toggle', [
                'toggleId' => $toggleId,
                'panelId' => $panelId,
                'open' => $open,
                'value' => $open ? 0 : $id,
                'folder' => $certification,
                'countLabel' => $countLabel($certification),
                'formId' => 'question-certification-toggle',
                'action' => $url . '#' . $toggleId,
            ]) ?>
            <div id="<?= h($panelId) ?>" class="admin-tree-children"<?= $open ? '' : ' hidden' ?>>
            <?php if ($open) : ?>
                <?php if ($tree['duplicatePlacements']) : ?>
                    <p class="small text-body-secondary mb-2">複数の試験版に収録された問題は、資格と全体で1問として数えます。</p>
                <?php endif; ?>
                <?= $this->element('admin_question_folders', compact(
                    'tree',
                    'countLabel',
                    'certification',
                    'url',
                    'id',
                    'pagination',
                    'examState',
                )) ?>
                <?= $pagination('試験版', 'examPage', $certState + ['exam' => 0], '#' . $toggleId) ?>
            <?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
    <?= $pagination('資格', 'page', ['expanded' => 0]) ?>
<?php endif; ?>
