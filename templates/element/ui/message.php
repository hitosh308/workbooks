<?php
[$kind, $label] = match ($tone ?? 'info') {
    'success' => ['success', '完了'],
    'warning' => ['warning', '注意'],
    'error' => ['danger', 'エラー'],
    default => ['info', 'お知らせ'],
};
?>
<div class="alert alert-<?= $kind ?>" role="<?= $kind === 'danger' ? 'alert' : 'status' ?>">
    <strong><?= $label ?></strong> <?= h($message) ?>
</div>
