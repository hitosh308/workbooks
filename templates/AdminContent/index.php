<?php
$title = \App\Service\Admin\ContentCatalog::SCREENS[$section];
$this->assign('title', $title);
$url = '/admin/' . $section;
?>
<h1><?= h($title) ?></h1>
<?= $this->element('admin_content_navigation') ?>
<form method="get" action="<?= h($url) ?>" class="admin-filter">
    <div><label for="q">キーワード</label>
    <input id="q" name="q" value="<?= h($q) ?>" maxlength="200"></div>
    <button class="btn btn-primary">検索</button>
</form>
<?php if (!$rows) : ?><p>該当する項目はありません。</p><?php endif; ?>
<ul class="list-group">
<?php foreach ($rows as $row) : ?>
<li class="list-group-item admin-catalog-row">
    <div>
        <strong><?= $this->Html->link(($row['name'] ?? $row['code']) . ' 詳細', $url . '?' . http_build_query(['cert' => $row['cert'], 'id' => $row['id']])) ?></strong>
        <div class="small text-body-secondary"><?= h($row['certification'] ?? '') ?> <?= h($row['code']) ?></div>
    </div>
    <div><?= $this->element('admin_status', ['status' => $row['status']]) ?></div>
    <div>
        <?php if (isset($row['exams'])) : ?> 試験版 <?= (int)$row['exams'] ?>件<?php endif; ?>
        <?php if (isset($row['included'])) : ?> 有効収録 <?= (int)$row['included'] ?>問<?php endif; ?>
        <?php if (isset($row['available'])) : ?> 演習可能 <?= (int)$row['available'] ?>問
            · 実力テスト <?= $row['test_enabled'] ? '提供（' . (int)$row['default_test_count'] . '問）' : '停止' ?>
            <?= $row['default_exam_version_id'] == $row['id'] ? ' · 標準版' : '' ?>
        <?php endif; ?>
        <?php if (isset($row['versions'])) : ?> 問題版 <?= (int)$row['versions'] ?>件<?php endif; ?>
    </div>
</li>
<?php endforeach; ?>
</ul>
<nav class="admin-pages" aria-label="検索結果ページ">
<?php foreach (['前へ' => $page - 1, '次へ' => $more ? $page + 1 : 0] as $label => $number) : ?>
    <?php if ($number > 0) : ?><?= $this->Html->link($label, $url . '?' . http_build_query(['q' => $q, 'page' => $number])) ?><?php endif; ?>
<?php endforeach; ?>
</nav>
