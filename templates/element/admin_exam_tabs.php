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
