<?php $this->assign('title', !empty($pending) ? '初回パスワード変更' : '管理者ログイン'); ?>
<h1><?= h($this->fetch('title')) ?></h1>
<?php if (!empty($pending)) : ?>
<p>管理操作を始めるには、仮パスワードを変更してください。</p>
<?= $this->element('admin_password', ['first' => true]) ?>
<?= $this->Form->create(null, ['url' => '/admin/logout']) ?>
<button class="btn btn-outline-secondary mt-4">ログアウト</button>
<?= $this->Form->end() ?>
<?php else : ?>
<?= $this->Form->create(null, ['url' => '/admin/login']) ?>
<?= $this->Ui->adminControl('login_id', ['class' => 'form-control mb-2', 'type' => 'text', 'label' => '管理者ID', 'autocomplete' => 'username', 'required' => true]) ?>
<?= $this->Ui->adminControl('password', ['label' => 'パスワード', 'type' => 'password', 'class' => 'form-control mb-2', 'autocomplete' => 'current-password', 'required' => true]) ?>
<button class="btn btn-primary mt-2">ログイン</button>
<?= $this->Form->end() ?>
<?php endif; ?>
