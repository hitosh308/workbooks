<?php
$title = $reviewMode ? '品質・公開管理' : 'コンテンツ一括登録';
$base = $reviewMode ? '/admin/quality' : '/admin/imports';
$this->assign('title', $title);
?>
<h1><?= h($title) ?></h1>
<?= $this->element('admin_content_navigation') ?>
<?php if (isset($aut)) : ?>
    <?= $this->element('aut_publication') ?>
<?php endif; ?>
<h2>ファイルの検証</h2>
<?php if (!$reviewMode) : ?>
    <p>資格に関連付けるカテゴリは<a href="/admin/categories">カテゴリ管理</a>で事前に登録してください。</p>
<?php endif; ?>
<?= $this->Form->create(null, ['type' => 'file', 'url' => $base . '/validate']) ?>
<?= $this->Form->control('file', ['type' => 'file', 'label' => $reviewMode ? '独立AIレビューJSON（2 MiBまで）' : '登録用JSONまたはZIP（8 MiBまで）', 'accept' => $reviewMode ? '.json' : '.json,.zip', 'required' => true]) ?>
<button class="btn btn-primary my-2">Dry Run</button>
<?= $this->Form->end() ?>
<?php if (!$reviewMode) : ?>
    <?= $this->Html->link('作問用コンテンツをエクスポート', '/admin/imports/export') ?>
<?php endif; ?>
<?php if (isset($batch_id)) : ?>
<h2 class="mt-4">検証・登録結果</h2>
<p><?= h($package_id) ?> · <?= $this->element('admin_status', ['status' => $status]) ?></p>
<p><?= in_array($status, ['FAILED', 'COMMITTED'], true) ? '確定件数' : '検証時の予定件数' ?>　追加 <?= h($counts['created']) ?>　更新 <?= h($counts['updated']) ?>　スキップ <?= h($counts['skipped']) ?>
　警告 <?= h($counts['warnings']) ?>　エラー <?= h($counts['errors']) ?></p>
<ul><?php foreach ($issues as $issue) : ?>
<li class="py-1"><?= $this->element('admin_status', ['status' => $issue['severity']]) ?>
    <?= h($issue['path'] . ' ' . $issue['message']) ?></li>
    <?php endforeach; ?></ul>
<div class="table-responsive" tabindex="0" role="region" aria-label="検証時の対象別差分">
<table class="table align-middle caption-top"><caption>検証時の対象別差分</caption><thead><tr><th>項目</th><th>管理コード・版</th><th>操作</th><th>変更内容</th></tr></thead><tbody>
    <?php foreach ($diff as $change) :
        ?><tr><td><?= h($change['path']) ?></td><td><?= h($change['target']) ?></td><td><?= h($change['action']) ?></td><td>
        <?php foreach ($change['changes'] as $field) : ?>
<div><?= h($field['field']) ?> <?= array_key_exists('from', $field) ? h($field['from']) . ' → ' . h($field['to']) : '' ?></div>
        <?php endforeach; ?></td></tr><?php
    endforeach; ?>
</tbody></table>
</div>
    <?php if ($version_hashes) : ?>
<h3>登録時の問題版ハッシュ</h3>
<ul><?php foreach ($version_hashes as $target => $digest) : ?>
<li><?= h($target) ?> <code class="text-break"><?= h($digest) ?></code></li>
    <?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($status === 'VALIDATED') : ?>
        <?= $this->Form->create(null, ['url' => $base . '/' . $batch_id . '/commit']) ?>
        <?= $this->Form->hidden('operation_id', ['value' => $operation]) ?>
        <?= $this->Form->hidden('package_hash', ['value' => $package_hash]) ?>
<button class="btn btn-primary">再検証して全件登録</button>
        <?= $this->Form->end() ?>
    <?php endif; ?>
    <?= $this->Html->link('登録履歴へ', $base) ?>
<?php else : ?>
<h2 class="mt-4">自分の登録履歴（最新100件）</h2>
<ul><?php foreach ($history as $row) : ?>
<li><?= $this->Html->link($row['package_uuid'], $base . '/' . $row['batch_id']) ?> · <?= $this->element('admin_status', ['status' => $row['status']]) ?> · <?= h(gmdate('Y-m-d H:i', strtotime($row['modified'] . ' UTC') + 32400)) ?> JST</li>
    <?php endforeach; ?></ul>
<?php endif; ?>
<?php if (isset($reviews)) : ?>
    <?= $this->element('publication') ?>
<?php endif; ?>
