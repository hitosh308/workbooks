<?php
use App\Service\Content\Queue\Aut017Plan;

$this->assign('title', '自動作問管理');
$tabs = ['reservations' => '作問予約', 'adhoc' => '随時作問', 'history' => '実行履歴', 'settings' => '作問設定'];
$url = static fn(array $query = []): string => $path . '?' . http_build_query(['tab' => $tab] + $query);
$label = static fn(string $status): string => match ($status) {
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
$issueMessage = static function (?string $reason): ?string {
    return match ($reason) {
        'aut017_stopped', 'queue_stopped' => '自動作問が停止中です。作問設定と運用上の停止状態を確認してください。',
        'aut017_skill' => '作問設定で配備済みの共通制作設定を適用してください。',
        'aut017_quality' => '発行に対応した品質ルール版を設定してください。',
        'aut017_edition_disabled' => '試験版の作問が無効です。',
        'aut017_settings', 'aut017_master', 'aut017_reservation' => '承認済み設定と問題数を作問設定で確認してください。',
        'aut017_media_limit', 'aut017_group_count', 'aut017_group_limit' => Aut017Plan::reservationMessage($reason),
        'aut017_request_capacity' => '制作依頼が配布上限を超えています。',
        'aut017_normal_reserved' => '当日の通常予約を発行・確定してから、随時作問を実行してください。',
        'aut017_duplicate', 'aut017_limit' => '当日の予約と日次制作上限を確認してください。',
        'aut017_prior_issuing', 'aut017_prior_pending' => '先行依頼の受信・終了処置を実行履歴で確認してください。',
        'aut017_prior_unverified', 'comparison_missing', 'aut017_original' => '比較に必要な原本や範囲が未確認です。',
        'aut017_distribution_unconfirmed' => 'Driveの固定配布物とDBの発行記録が一致しません。',
        'busy' => '発行・受信または保全が実行中です。終了後に同じ依頼で再試行してください。',
        'transport', 'deadline', 'rate_limit', 'aut017_result_unknown' =>
            '発行処理の応答を確認できませんでした。配布状況を確認し、必要なら同じ依頼で再試行してください。',
        'aut017_cli_unavailable', 'private_configuration', 'environment', 'aut017_disabled' =>
            '発行を実行できませんでした。対象環境の発行設定を確認してください。',
        'maintenance' => '配備・復元等で発行を停止中です。運用再開後に同じ依頼で再試行してください。',
        'permission', 'authentication' => 'Driveへの接続設定とアクセス権を確認してください。',
        'aut017_date' => '制作日が変わりました。実行履歴で配布状況を確認してください。',
        'aut017_retry_exists' => '再作問依頼が作成済みです。元の依頼の実行履歴を確認してください。',
        'aut017_retry_source' => '元の依頼の登録結果を実行履歴で確認してください。',
        'aut017_request_conflict', 'aut017_unissued' => '依頼の状態を実行履歴で確認してください。',
        'aut017_preparation' => '発行条件を満たしていません。作問設定や先行依頼の状態を確認してください。',
        default => null,
    };
};
$issuanceError = static function (?string $json) use ($issueMessage): ?string {
    $conditions = $json === null ? [] : json_decode($json, true, 64, JSON_THROW_ON_ERROR);

    return $issueMessage($conditions['preparation_error'] ?? null);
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
<?= $this->element('aut_production/' . $tab, compact('url', 'label', 'issuanceError', 'issueMessage')) ?>
