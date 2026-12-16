<?php
use App\Service\Admin\AdminPassword;
?>
<?= $this->Form->create(null, ['url' => '/admin/password/change']) ?>
<?php if (empty($first)) : ?>
<?= $this->Ui->adminControl('current', ['label' => '現在のパスワード', 'type' => 'password', 'class' => 'form-control mb-2', 'autocomplete' => 'current-password', 'required' => true]) ?>
<?php endif; ?>
<?= $this->Ui->adminControl('password', ['label' => '新しいパスワード（' . AdminPassword::lengthRequirement() . '）', 'type' => 'password', 'class' => 'form-control mb-2', 'autocomplete' => 'new-password', 'required' => true]) ?>
<button class="btn btn-primary mt-2">変更して再ログイン</button>
<?= $this->Form->end() ?>
