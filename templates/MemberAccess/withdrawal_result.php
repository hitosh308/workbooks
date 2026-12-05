<?php
declare(strict_types=1);

/** @var string $result */
[$title, $message] = match ($result) {
    'completed' => ['退会が完了しました', '会員情報と学習データを削除し、すべての端末からログアウトしました。'],
    'processing' => ['退会が確定しました', '削除処理中です。退会は取り消せません。'],
    'unconfirmed' => ['退会は確定していません', '退会手続きの画面で状態を確認してください。'],
    default => ['退会の確定状態を確認できません', '処理の安全性を確認できなかったため、完了結果を表示できません。'],
};
$this->assign('title', $title);
?>
<main class="container py-4">
    <h1><?= h($title) ?></h1>
    <p><?= h($message) ?></p>
    <?php if ($result === 'unconfirmed') : ?>
        <p><?= $this->Html->link('退会手続きへ戻る', '/account/withdrawal') ?></p>
    <?php else : ?>
        <p><?= $this->Html->link('トップページへ戻る', '/') ?></p>
    <?php endif; ?>
</main>
