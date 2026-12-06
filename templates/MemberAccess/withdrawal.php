<?php $this->assign('title', '退会'); ?>
<div class="ui-reading account-page account-panel mx-auto">
    <h1>退会</h1>
    <?php if (!$withdrawalEnabled) : ?>
    <?= $this->element('ui/message', [
        'tone' => 'warning',
        'message' => '現在、退会手続きを開始できません。',
    ]) ?>
    <?php endif; ?>
    <p>対象アカウント <strong class="text-break"><?= h($account['email']) ?></strong></p>
    <h2 class="h4">退会すると削除される情報</h2>
    <ul>
        <li>会員情報と規約等への同意記録</li>
        <li>学習履歴、回答、ブックマーク</li>
        <li>実力テストの途中回答と成績</li>
        <li>学習設定</li>
    </ul>
    <p class="alert alert-warning">退会の確定後は取り消せません。すべての端末でログアウトされ、再登録しても以前の学習履歴は引き継がれません。</p>
    <p>退会後も、ゲストとして学習できます。</p>
    <p>バックアップは30日間保持されます。ログや例外的に保持する情報の取り扱いは、<?= $this->Html->link(
        'プライバシーポリシー',
        '/account/login/policy/' . $privacy['id'] . '/' . $privacy['hash'],
    ) ?>をご確認ください。</p>
    <?php if ($withdrawalEnabled) : ?>
        <?php if ($withdrawalProof) : ?>
            <h2 class="h4">退会の最終確認</h2>
            <p role="status">Google で本人確認ができました。退会はまだ確定していません。</p>
            <?= $this->Form->create(null, ['url' => '/account/withdrawal/confirm']) ?>
            <?= $this->Form->hidden('account_context', ['value' => $memberLogoutContext]) ?>
            <?= $this->Form->hidden('withdrawal_operation', ['value' => $withdrawalProof['operation']]) ?>
            <?= $this->Form->hidden('withdrawal_context', ['value' => $withdrawalProof['context']]) ?>
            <label class="d-block mb-3">
                <input type="checkbox" name="confirmed" value="1" required>
                削除内容を確認し、退会を希望します。
            </label>
            <?= $this->Form->button('退会を確定する', ['class' => 'btn btn-danger']) ?>
            <?= $this->Form->end() ?>
        <?php endif; ?>
        <h2 class="h4">本人確認</h2>
        <?= $this->Form->create(null, ['url' => '/account/withdrawal/reauth']) ?>
        <?= $this->Form->hidden('account_context', ['value' => $memberLogoutContext]) ?>
        <?= $this->Form->button('Google で本人確認', ['name' => 'intent', 'value' => 'start', 'class' => 'btn btn-primary']) ?>
        <?= $this->Form->button('本人確認を取り消す', ['name' => 'intent', 'value' => 'cancel', 'class' => 'btn btn-outline-secondary']) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
    <p><?= $this->Html->link('会員設定に戻る', '/account/settings', ['class' => 'btn btn-outline-secondary']) ?></p>
</div>
