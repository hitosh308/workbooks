<?php
use App\Service\Admin\AutProduction;
use App\Service\Content\Queue\Aut017Plan;

$this->assign('title', '自動作問管理');
$tabs = ['reservations' => '作問予約', 'history' => '実行履歴', 'settings' => '作問設定'];
$url = static fn (array $query = []): string => $path . '?' . http_build_query(['tab' => $tab] + $query);
$label = static fn (string $status): string => match ($status) {
    'RESERVED' => '予約済み',
    'CANCELLED' => '取消済み',
    'ISSUING' => '発行確認待ち',
    'ISSUED' => '発行済み',
    'RECEIPT_PENDING' => '受信確認待ち',
    'ABANDONED' => '終了処置済み',
    'COMPLETED_ZERO' => '0件完了',
    'RUNNING' => '実行中',
    'COMPLETED' => '完了',
    'FAILED' => '失敗',
    'PARTIAL', 'PARTIALLY_COMPLETED' => '一部完了',
    'REGISTERED' => '登録済み',
    'HELD' => '保留',
    'REJECTED' => '登録拒否',
    default => $status,
};
$issuanceError = static function (?string $json): ?string {
    $conditions = $json === null ? [] : json_decode($json, true, 64, JSON_THROW_ON_ERROR);

    return match ($conditions['preparation_error'] ?? null) {
        'aut017_stopped' => 'システム全体の自動作問が停止中です。',
        'aut017_skill' => '作問設定で配備済みの共通制作設定を適用してください。',
        'aut017_quality' => '発行に対応した品質ルール版を設定してください。',
        'aut017_edition_disabled' => '試験版の作問が無効です。',
        'aut017_settings', 'aut017_master' => '承認済み設定と根拠資料・知識項目の関連を確認してください。',
        'aut017_media_limit', 'aut017_group_count', 'aut017_group_limit' =>
            Aut017Plan::reservationMessage($conditions['preparation_error']),
        'aut017_request_capacity' => '制作依頼が配布上限を超えています。',
        'aut017_duplicate', 'aut017_limit' => '当日の予約と日次制作上限を確認してください。',
        'aut017_prior_pending' => '先行依頼の受信・終了処置を実行履歴で確認してください。',
        'aut017_prior_unverified', 'comparison_missing', 'aut017_original' => '比較に必要な原本や範囲が未確認です。',
        'aut017_distribution_unconfirmed' => 'Driveの固定配布物とDBの発行記録が一致しません。',
        default => null,
    };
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
<?php if ($blockedDate !== null) : ?>
    <p class="alert alert-warning" role="alert">
        <?= h($blockedDate) ?>（JST）分の発行確認が完了していないため、制作依頼の発行を停止しています。
    </p>
<?php endif; ?>
<?= $this->element('aut_production/' . $tab, compact('url', 'label', 'issuanceError')) ?>
