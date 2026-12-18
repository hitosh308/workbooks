<?php
use App\Service\Admin\AutProduction;

$this->assign('title', '自動作問管理');
$tabs = ['reservations' => '作問予約', 'history' => '実行履歴', 'settings' => '作問設定'];
$url = static fn (array $query = []): string => $path . '?' . http_build_query(['tab' => $tab] + $query);
$label = static fn (string $status): string => match ($status) {
    'RESERVED' => '予約済み',
    'CANCELLED' => '取消済み',
    'ISSUED' => '発行済み',
    'RUNNING' => '実行中',
    'COMPLETED' => '完了',
    'FAILED' => '失敗',
    'PARTIAL', 'PARTIALLY_COMPLETED' => '一部完了',
    'REGISTERED' => '登録済み',
    'HELD' => '保留',
    'REJECTED' => '登録拒否',
    default => $status,
};
?>
<?= $this->element('admin_content_navigation') ?>
<h1>自動作問管理</h1>
<nav aria-label="自動作問管理のタブ" class="mb-3">
    <ul class="nav nav-tabs flex-wrap">
        <?php foreach ($tabs as $key => $title) : ?>
            <li class="nav-item">
                <?= $this->Html->link($title, $path . '?tab=' . $key, [
                    'class' => 'nav-link' . ($tab === $key ? ' active' : ''),
                ] + ($tab === $key ? ['aria-current' => 'page'] : [])) ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php if (isset($notice)) : ?>
    <p class="alert alert-success" role="status"><?= h($notice) ?></p>
<?php endif; ?>
<?php if (isset($message)) : ?>
    <div class="alert alert-danger text-break" role="alert"><?= nl2br(h($message)) ?></div>
<?php endif; ?>
<?= $this->element('aut_production/' . $tab, compact('url', 'label')) ?>
