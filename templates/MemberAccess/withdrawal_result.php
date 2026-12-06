<?php
declare(strict_types=1);

/** @var string $result */
[$title, $message] = match ($result) {
    'completed' => ['退会が完了しました', '会員情報と学習データを削除し、すべての端末からログアウトしました。'],
    'processing' => [
        '退会が確定しました',
        '削除処理中です。退会は取り消せません。処理状況を確認する場合は、運営窓口へお問い合わせください。',
    ],
    'unconfirmed' => ['退会は確定していません', '退会手続きの画面で状態を確認してください。'],
    default => [
        '退会の確定状態を確認できません',
        '確定状態の確認が必要です。退会手続きを再送せず、運営窓口へお問い合わせください。',
    ],
};
$this->assign('title', $title);
?>
<div class="ui-reading account-page account-panel mx-auto">
    <h1><?= h($title) ?></h1>
    <?= $this->element('ui/message', [
        'tone' => $result === 'completed' ? 'success' : 'warning',
        'message' => $message,
    ]) ?>
    <?php if ($result === 'unconfirmed') : ?>
        <p><?= $this->Html->link('退会手続きへ戻る', '/account/withdrawal') ?></p>
    <?php else : ?>
        <p><?= $this->Html->link('トップページへ戻る', '/') ?></p>
    <?php endif; ?>
</div>
