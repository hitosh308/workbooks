<?php
use App\Service\Admin\PresentationCatalog;
?>
<div class="row g-3 mt-1">
    <div class="col-md-6">
        <?= $this->Form->control('reason', ['label' => '操作理由', 'options' => PresentationCatalog::REASONS,
            'empty' => '選択してください', 'required' => true, 'class' => 'form-select', 'id' => $prefix . '-reason']) ?>
    </div>
    <div class="col-md-6">
        <?= $this->Form->control('current', ['label' => '本人のパスワード（再認証）', 'type' => 'password',
            'required' => true, 'autocomplete' => 'current-password', 'class' => 'form-control', 'id' => $prefix . '-current']) ?>
    </div>
</div>
