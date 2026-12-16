<?php $this->assign('title', '管理者アカウント管理'); ?>
<h1>管理者アカウント管理</h1>
<?= $this->element('admin_content_navigation') ?>
<?php $this->set('administratorLabel', $login . '（' . $role . '）'); ?>
<h2>本人パスワード変更</h2>
<?= $this->element('admin_password') ?>
<?php if ($role === 'OWNER') : ?>
<h2 class="mt-4">管理者一覧</h2>
<div class="table-responsive" role="region" aria-label="管理者一覧" tabindex="0">
    <table class="table align-middle">
        <thead><tr><th scope="col">管理者ID</th><th scope="col">権限</th><th scope="col">状態</th></tr></thead>
        <tbody>
        <?php foreach ($accounts as $account) : ?>
            <tr>
                <th scope="row"><?= h($account['login_id']) ?></th>
                <td><?= h($account['role']) ?></td>
                <td><?= $this->element('admin_status', ['status' => $account['status']]) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php foreach (['add' => '管理者追加', 'reset' => '仮パスワード再発行', 'disable' => '管理者無効化'] as $action => $label) : ?>
<section class="admin-account-action" aria-labelledby="title-<?= $action ?>">
<h2 id="title-<?= $action ?>" class="mt-4"><?= h($label) ?></h2>
<?= $this->Form->create(null, ['url' => '/admin/accounts/actions/' . $action, 'autocomplete' => 'off']) ?>
<?= $this->Ui->adminControl('login_id', ['class' => 'form-control mb-2', 'type' => 'text', 'id' => $action . '-login', 'label' => '対象の管理者ID', 'required' => true, 'maxlength' => 64]) ?>
<?php if ($action === 'add') : ?>
<?= $this->Ui->adminControl('role', ['class' => 'form-select mb-2', 'label' => '権限',
    'options' => ['ADMIN' => 'ADMIN', 'OWNER' => 'OWNER'], 'requiredBadge' => true]) ?>
<?php endif; ?>
<?= $this->Ui->adminControl('reason', ['id' => $action . '-reason', 'label' => '操作理由', 'class' => 'form-select mb-2',
    'options' => \App\Service\Admin\AdminAuth::REASONS, 'empty' => '選択してください', 'required' => true]) ?>
<?= $this->Ui->adminControl('current', ['id' => $action . '-current', 'label' => '本人のパスワード（再認証）', 'type' => 'password', 'class' => 'form-control mb-2', 'autocomplete' => 'current-password', 'required' => true]) ?>
<button class="btn <?= $action === 'disable' ? 'btn-outline-danger' : 'btn-outline-primary' ?> mt-2"><?= h($label) ?></button>
<?= $this->Form->end() ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => '/admin/logout']) ?>
<button class="btn btn-outline-secondary mt-4">ログアウト</button>
<?= $this->Form->end() ?>
