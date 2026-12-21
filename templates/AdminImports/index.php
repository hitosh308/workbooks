<?php
$tab = $reviewMode ? 'quality' : 'imports';
$base = '/admin/' . $tab;
$panel = $panel ?? ($reviewMode ? 'manual' : 'upload');
$historyActive = in_array($panel, ['history', 'reviews'], true);
$showScopeCodes = $panel !== 'aut';
$context = $reviewMode ? $qualityQuery : ($scope?->query() ?? []);
$scopeQuery = $scope?->query() ?? [];
$linkTo = static fn(string $path, array $query, string $anchor = ''): string =>
    $path . ($query ? '?' . http_build_query($query) : '') . $anchor;
$url = static function (string $path = '', array $changes = [], string $anchor = '') use ($base, $context): string {
    $query = http_build_query($changes + $context);

    return $base . $path . ($query === '' ? '' : '?' . $query) . $anchor;
};
?>
<?= $this->element('admin_question_tabs', compact('tab', 'scope', 'listState', 'qualityQuery', 'historyActive', 'showScopeCodes')) ?>
<?php if ($historyActive) : ?>
    <nav class="mb-3 d-flex gap-3 flex-wrap" aria-label="履歴・証跡の管理項目">
        <?= $this->Html->link('登録履歴', $linkTo('/admin/imports', $scopeQuery + ['panel' => 'history']),
            !$reviewMode ? ['aria-current' => 'page'] : []) ?>
        <?= $this->Html->link('レビュー履歴', $linkTo('/admin/quality', $scopeQuery + ['panel' => 'reviews']),
            $panel === 'reviews' ? ['aria-current' => 'page'] : []) ?>
        <?= $this->Html->link('承認セット', $linkTo('/admin/quality', $scopeQuery + ['panel' => 'history'], '#approval-sets')) ?>
        <?= $this->Html->link('公開履歴・監査証跡', $linkTo('/admin/quality', $scopeQuery + ['panel' => 'history'], '#publication-history')) ?>
    </nav>
<?php elseif ($reviewMode) : ?>
    <nav class="mb-3 d-flex gap-3 flex-wrap" aria-label="品質・公開管理の操作">
        <?= $this->Html->link('自動作問', $linkTo($base, $scopeQuery),
            $panel === 'aut' ? ['aria-current' => 'page'] : []) ?>
        <?= $this->Html->link('手動登録の品質レビュー', $linkTo($base, $scopeQuery + ['panel' => 'manual']),
            $panel === 'manual' ? ['aria-current' => 'page'] : []) ?>
    </nav>
<?php endif; ?>
<?php if ($panel === 'aut') : ?>
    <?= $this->element('aut_publication', compact('aut', 'autApproval', 'autError', 'autSelected', 'context', 'url')) ?>
<?php elseif ($reviewMode && in_array($panel, ['history', 'reviews'], true)) : ?>
    <?= $this->element('publication', compact('context', 'url', 'panel')) ?>
<?php elseif (!$historyActive) : ?>
<section id="manual-quality" aria-labelledby="manual-upload-title">
<h2 id="manual-upload-title"><?= $reviewMode ? '手動登録の品質レビュー' : 'コンテンツファイルの検証' ?></h2>
<?php if (!$reviewMode) : ?>
    <p>資格に関連付ける分野は<a href="/admin/categories">分野管理</a>で事前に登録してください。</p>
<?php endif; ?>
<?php if ($scope !== null) : ?>
    <p>検証結果の資格・試験版コードを確認してから確定してください。登録対象はファイルで指定します。</p>
<?php endif; ?>
<?= $this->Form->create(null, ['type' => 'file', 'url' => $url('/validate')]) ?>
<?= $this->Ui->adminControl('file', ['type' => 'file', 'label' => $reviewMode ? '独立AIレビューJSON（2 MiBまで）' : '登録用JSONまたはZIP（8 MiBまで）', 'accept' => $reviewMode ? '.json' : '.json,.zip', 'required' => true]) ?>
<button class="btn btn-primary my-2">Dry Run</button>
<?= $this->Form->end() ?>
<?php if (!$reviewMode) : ?>
    <?= $this->Html->link('作問用コンテンツをエクスポート', '/admin/imports/export') ?>
    <?= $this->Html->link('大問を含むコンテンツをエクスポート', '/admin/imports/export?format=authoring-2') ?>
<?php endif; ?>
<?php if (isset($batch_id)) : ?>
<h2 class="mt-4">検証・登録結果</h2>
<p><?= h($package_id) ?> · <?= $this->element('admin_status', ['status' => $status]) ?></p>
<p><?= in_array($status, ['FAILED', 'COMMITTED'], true) ? '確定件数' : '検証時の予定件数' ?>　追加 <?= h($counts['created']) ?>　更新 <?= h($counts['updated']) ?>　スキップ <?= h($counts['skipped']) ?>
　警告 <?= h($counts['warnings']) ?>　エラー <?= h($counts['errors']) ?></p>
<?php if (isset($counts['question_groups'])) : ?>
    <p>大問 <?= h($counts['question_groups']) ?>組 · 小問 <?= h($counts['group_members']) ?>問</p>
<?php endif; ?>
<ul><?php foreach ($issues as $issue) : ?>
<li class="py-1"><?= $this->element('admin_status', ['status' => $issue['severity']]) ?>
    <?= h($issue['path'] . ' ' . $issue['message']) ?></li>
    <?php endforeach; ?></ul>
<div class="table-responsive" tabindex="0" role="region" aria-label="検証時の対象別差分">
<table class="table align-middle caption-top"><caption>検証時の対象別差分</caption><thead><tr><th>項目</th><th>管理コード・版</th><th>操作</th><th>変更内容</th></tr></thead><tbody>
    <?php foreach ($diff as $change) :
        ?><tr><td><?= h($change['path']) ?></td><td><?= h($change['target']) ?></td><td><?= h($change['action']) ?></td><td>
        <?php foreach ($change['changes'] as $field) : ?>
<div><?= h($field['field']) ?> <?= array_key_exists('from', $field) ? h($field['from']) . ' → ' . h($field['to']) : h($field['to'] ?? '') ?></div>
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
    <?= $this->Html->link('登録履歴へ', $linkTo($base, $scopeQuery + [
        'panel' => $reviewMode ? 'reviews' : 'history',
    ])) ?>
<?php endif; ?>
</section>
    <?php if (isset($reviews)) : ?>
        <?= $this->element('publication', compact('context', 'url', 'panel')) ?>
    <?php elseif ($reviewMode && isset($batch_id)) : ?>
        <p class="mt-3"><?= $this->Html->link('問題版別レビューへ',
            $url(changes: ['panel' => 'manual'], anchor: '#manual-reviews')) ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if (isset($history) && $historyActive) : ?>
    <h2 class="mt-4"><?= $reviewMode ? '自分のレビュー登録履歴' : '自分の登録履歴' ?>（最新100件）</h2>
    <?php if (!$history) : ?><p>表示できる登録履歴はありません。</p><?php endif; ?>
    <ul class="text-break">
    <?php foreach ($history as $row) : ?>
        <li><?= $this->Html->link($row['package_uuid'], $url('/' . $row['batch_id'])) ?>
            · <?= $this->element('admin_status', ['status' => $row['status']]) ?>
            · <?= h(gmdate('Y-m-d H:i', strtotime($row['modified'] . ' UTC') + 32400)) ?> JST</li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
