<?php $this->assign('title', '管理者アカウント管理'); ?>
<h1>管理者アカウント管理</h1>
<?= $this->element('admin_content_navigation') ?>
<p><?= h($login) ?>（<?= h($role) ?>）</p>
<h2>本人パスワード変更</h2>
<?= $this->element('admin_password') ?>
<?php if ($role === 'OWNER') : ?>
<h2 class="mt-4">管理者一覧</h2>
<ul><?php foreach ($accounts as $account) : ?>
    <li><?= h($account['login_id']) ?> · <?= h($account['role']) ?> · <?= h($account['status']) ?></li>
<?php endforeach; ?></ul>
<?php foreach (['add' => '管理者追加', 'reset' => '仮パスワード再発行', 'disable' => '管理者無効化'] as $action => $label) : ?>
<section aria-labelledby="title-<?= $action ?>">
<h2 id="title-<?= $action ?>" class="mt-4"><?= h($label) ?></h2>
<?= $this->Form->create(null, ['url' => '/admin/accounts/actions/' . $action, 'autocomplete' => 'off']) ?>
<?= $this->Form->control('login_id', ['class' => 'form-control mb-2', 'type' => 'text', 'id' => $action . '-login', 'label' => '対象の管理者ID', 'required' => true, 'maxlength' => 64]) ?>
<?php if ($action === 'add') : ?>
<?= $this->Form->control('role', ['class' => 'form-select mb-2', 'label' => '権限', 'options' => ['ADMIN' => 'ADMIN', 'OWNER' => 'OWNER']]) ?>
<?php endif; ?>
<?= $this->Form->control('reason', ['id' => $action . '-reason', 'label' => '操作理由', 'class' => 'form-select mb-2',
    'options' => \App\Service\Admin\AdminAuth::REASONS, 'empty' => '選択してください', 'required' => true]) ?>
<?= $this->Form->control('current', ['id' => $action . '-current', 'label' => '本人のパスワード（再認証）', 'type' => 'password', 'class' => 'form-control mb-2', 'autocomplete' => 'current-password', 'required' => true]) ?>
<button class="btn btn-outline-primary mt-2"><?= h($label) ?></button>
<?= $this->Form->end() ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => '/admin/logout']) ?>
<button class="btn btn-outline-secondary mt-4">ログアウト</button>
<?= $this->Form->end() ?>
