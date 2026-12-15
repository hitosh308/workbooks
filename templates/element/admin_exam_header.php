<?php
$basicUrl = '/admin/exam-versions?' . http_build_query([
    'cert' => $certification['id'], 'id' => $examVersion['id'],
]);
$catalogUrl = '/admin/catalog/' . (int)$certification['id'] . '/' . (int)$examVersion['id'];
$tabs = [
    'basic' => ['基本情報', $basicUrl],
    'metrics' => ['指標', $catalogUrl . '/metrics'],
    'schedule' => ['試験日程', $catalogUrl . '/schedule'],
    'materials' => ['教材', $catalogUrl . '/materials'],
];
?>
<h1>試験版管理</h1>
<p><a href="/admin/exam-versions">試験版一覧へ戻る</a></p>
<p class="mb-2">
    <?= h($certification['name']) ?> · <?= h($certification['code']) ?>
    <?= $this->element('admin_status', ['status' => $certification['status']]) ?>
</p>
<h2><?= h($examVersion['name']) ?></h2>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <span class="text-body-secondary"><?= h($examVersion['code']) ?></span>
    <?= $this->element('admin_status', ['status' => $examVersion['status']]) ?>
    <a class="btn btn-outline-primary btn-sm ms-md-auto"
        href="<?= h($basicUrl . ($reference ? '' : '&panel=scope')) ?>"
        <?php if (!$reference) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>>
        <?= $reference ? '基本情報へ戻る' : '出題範囲を参照' ?>
    </a>
</div>
<?php if (!$reference) : ?>
<nav aria-label="試験版の管理項目" class="mb-4">
    <ul class="nav nav-tabs flex-wrap">
    <?php foreach ($tabs as $key => [$label, $url]) : ?>
        <li class="nav-item">
            <a class="nav-link<?= $activeTab === $key ? ' active' : '' ?>"
                <?= $activeTab === $key ? 'aria-current="page"' : '' ?> href="<?= h($url) ?>"><?= h($label) ?></a>
        </li>
    <?php endforeach; ?>
    </ul>
</nav>
<?php endif; ?>
