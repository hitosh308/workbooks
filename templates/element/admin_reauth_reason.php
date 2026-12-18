<template data-reauth-reason>
    <?= $this->Ui->adminControl('reason', ($options ?? []) + [
        'label' => '操作理由', 'required' => true, 'id' => 'admin-reauth-reason',
        'class' => isset($options['options']) ? 'form-select' : 'form-control',
    ]) ?>
</template>
