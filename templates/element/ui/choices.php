<?php
$options = [];
foreach ($choices as $choice) {
    $options[$choice['id']] = $choice['label'];
}
$multiple = ($mode ?? 'single') === 'multiple';
?>
<fieldset class="mb-3 ui-choices">
    <legend><?= h($legend) ?></legend>
    <?php if ($multiple) : ?>
        <?= $this->Form->multiCheckbox($name, $options, ['class' => 'form-check-input']) ?>
    <?php else : ?>
        <?= $this->Form->radio($name, $options, ['class' => 'form-check-input', 'required' => $required ?? false]) ?>
    <?php endif; ?>
</fieldset>
