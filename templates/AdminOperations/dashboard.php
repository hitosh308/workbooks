<?php
$this->assign('title', '管理者ダッシュボード');
$menu = ['certifications' => '資格管理', 'exam-versions' => '試験版管理', 'questions' => '問題管理',
    'imports' => '一括登録', 'quality' => '品質・公開管理', 'question-reports' => '誤り報告管理',
    'members' => '会員管理', 'accounts' => '管理者アカウント管理'];
?>
<?= $this->element('admin_content_navigation', ['links' => ['' => 'ダッシュボード'] + $menu]) ?>
<h1>管理者ダッシュボード</h1>
<dl class="admin-metrics">
<?php foreach (['certifications' => '公開資格数', 'questions' => '公開問題数', 'awaiting' => '承認待ち', 'reports' => '未対応報告'] as $key => $label) : ?>
<div><dt><?= h($label) ?></dt><dd><?= h($counts[$key]) ?>件</dd></div>
<?php endforeach; ?>
</dl>
<nav aria-label="管理画面"><ul class="admin-shortcuts">
<?php foreach ($menu as $path => $label) : ?>
<li><?= $this->Html->link($label, '/admin/' . $path) ?></li>
<?php endforeach; ?>
</ul></nav>
<h2>最近の登録履歴</h2>
<?php if (!$imports) : ?><p>登録履歴はありません。</p><?php endif; ?>
<ul><?php foreach ($imports as $row) : ?>
<li>登録番号 <?= h($row['id']) ?> ／ <?= $this->element('admin_status', ['status' => $row['status']]) ?> ／ <?= h((new DateTimeImmutable($row['created'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i')) ?> JST</li>
<?php endforeach; ?></ul>
<h2>収録資格リクエスト</h2>
<?php if (!$requests) : ?><p>リクエストはありません。</p><?php endif; ?>
<ul><?php foreach ($requests as $row) : ?><li><?= h($row['normalized_name']) ?> ／ <?= h($row['total']) ?>件</li><?php endforeach; ?></ul>
