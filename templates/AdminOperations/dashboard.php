<?php
$this->assign('title', '管理者ダッシュボード');
$metrics = ['certifications' => '公開資格数', 'questions' => '公開問題数', 'awaiting' => '承認待ち'];
if (isset($counts['reports'])) {
    $metrics['reports'] = '未対応報告';
}
?>
<?= $this->element('admin_content_navigation') ?>
<h1>管理者ダッシュボード</h1>
<dl class="admin-metrics">
<?php foreach ($metrics as $key => $label) : ?>
<div><dt><?= h($label) ?></dt><dd><?= h($counts[$key]) ?>件</dd></div>
<?php endforeach; ?>
</dl>
<nav aria-label="管理画面"><ul class="admin-shortcuts">
<?php foreach (array_slice($this->get('adminNavigation'), 1) as $item) : ?>
<li><?= $this->Html->link($item['label'], $item['url']) ?></li>
<?php endforeach; ?>
</ul></nav>
<h2>最近の登録履歴</h2>
<?php if (!$imports) : ?><p>登録履歴はありません。</p><?php endif; ?>
<ul><?php foreach ($imports as $row) : ?>
<li>登録番号 <?= h($row['id']) ?> ／ <?= $this->element('admin_status', ['status' => $row['status']]) ?> ／ <?= h((new DateTimeImmutable($row['created'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i')) ?> JST</li>
<?php endforeach; ?></ul>
<?php if (!\App\Service\Release\ReleaseMode::guest()) : ?>
<h2>収録資格リクエスト</h2>
<?php if (!$requests) : ?><p>リクエストはありません。</p><?php endif; ?>
<ul><?php foreach ($requests as $row) : ?><li><?= h($row['normalized_name']) ?> ／ <?= h($row['total']) ?>件</li><?php endforeach; ?></ul>
<?php endif; ?>
