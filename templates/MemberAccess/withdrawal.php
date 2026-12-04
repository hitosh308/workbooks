<?php $this->assign('title', '退会'); ?>
<div class="ui-reading">
    <h1>退会</h1>
    <?= $this->element('ui/message', [
        'tone' => 'warning',
        'message' => '現在、退会手続きを開始できません。',
    ]) ?>
    <p>対象アカウント <strong class="text-break"><?= h($account['email']) ?></strong></p>
    <h2 class="h4">退会すると削除される情報</h2>
    <ul>
        <li>会員情報と規約等への同意記録</li>
        <li>学習履歴、回答、ブックマーク</li>
        <li>実力テストの途中回答と成績</li>
        <li>学習設定</li>
    </ul>
    <p>退会の確定後は取り消せません。すべての端末でログアウトされ、再登録しても以前の学習履歴は引き継がれません。</p>
    <p>退会後も、ゲストとして学習できます。</p>
    <p>バックアップは30日間保持されます。ログや例外的に保持する情報の取り扱いは、<?= $this->Html->link(
        'プライバシーポリシー',
        '/account/login/policy/' . $privacy['id'] . '/' . $privacy['hash'],
    ) ?>をご確認ください。</p>
    <p><?= $this->Html->link('会員設定に戻る', '/account/settings', ['class' => 'btn btn-outline-secondary']) ?></p>
</div>
