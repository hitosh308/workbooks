<?php
$tab = $reviewMode ? 'quality' : 'imports';
$base = '/admin/' . $tab;
$context = $reviewMode ? $qualityQuery : ($scope?->query() ?? []);
$url = static function (string $path = '', array $changes = [], string $anchor = '') use ($base, $context): string {
    $query = http_build_query($changes + $context);

    return $base . $path . ($query === '' ? '' : '?' . $query) . $anchor;
};
?>
<?= $this->element('admin_question_tabs', compact('tab', 'scope', 'listState', 'qualityQuery')) ?>
<?php if (isset($reviews)) : ?>
    <ul class="list-inline mb-3">
        <li class="list-inline-item"><a href="#aut-publication">自動作問</a></li>
        <li class="list-inline-item"><a href="#manual-quality">手動登録</a></li>
        <li class="list-inline-item"><a href="#approval-sets">承認セット</a></li>
        <li class="list-inline-item"><a href="#publication-history">公開履歴</a></li>
    </ul>
    <?php if (isset($aut)) : ?>
        <?= $this->element('aut_publication', compact('context', 'url')) ?>
    <?php endif; ?>
<?php endif; ?>
<section id="manual-quality" aria-labelledby="manual-upload-title">
<h2 id="manual-upload-title"><?= $reviewMode ? '手動登録の品質レビュー' : 'コンテンツファイルの検証' ?></h2>
<?php if (!$reviewMode) : ?>
    <p>資格に関連付けるカテゴリは<a href="/admin/categories">カテゴリ管理</a>で事前に登録してください。</p>
<?php endif; ?>
<?php if ($scope !== null) : ?>
    <p>検証結果の資格・試験版コードを確認してから確定してください。登録対象はファイルで指定します。</p>
<?php endif; ?>
<?= $this->Form->create(null, ['type' => 'file', 'url' => $url('/validate')]) ?>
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
        <?= $this->Form->create(null, ['url' => $url('/' . $batch_id . '/commit')]) ?>
        <?= $this->Form->hidden('operation_id', ['value' => $operation]) ?>
        <?= $this->Form->hidden('package_hash', ['value' => $package_hash]) ?>
<button class="btn btn-primary">再検証して全件登録</button>
        <?= $this->Form->end() ?>
    <?php endif; ?>
    <?= $this->Html->link('登録履歴へ', $url(anchor: '#manual-quality')) ?>
<?php else : ?>
<h2 class="mt-4">自分の登録履歴（最新100件）</h2>
<ul><?php foreach ($history as $row) : ?>
<li><?= $this->Html->link($row['package_uuid'], $url('/' . $row['batch_id'])) ?> · <?= $this->element('admin_status', ['status' => $row['status']]) ?> · <?= h(gmdate('Y-m-d H:i', strtotime($row['modified'] . ' UTC') + 32400)) ?> JST</li>
    <?php endforeach; ?></ul>
<?php endif; ?>
</section>
<?php if (isset($reviews)) : ?>
    <?= $this->element('publication', compact('context', 'url')) ?>
<?php elseif ($reviewMode && isset($batch_id)) : ?>
    <p class="mt-3"><?= $this->Html->link('問題版別レビューへ', $url(anchor: '#manual-reviews')) ?></p>
<?php endif; ?>
