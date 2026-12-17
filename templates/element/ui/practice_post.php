<?php
if (isset($operationKind)) {
    $fields += $operationFields($operationKind, $fields, $operationTarget ?? null, $bookmarkBase ?? null);
}
?>
<?= $this->Form->create(null, ['url' => $url, 'class' => 'd-inline-block']) ?>
<?= $this->element('ui/practice_fields', ['fields' => $fields]) ?>
<?= $this->element('ui/button', [
    'label' => $label, 'submit' => true, 'variant' => $variant ?? 'primary',
    'iconPath' => $iconPath ?? null, 'buttonClass' => $buttonClass ?? '',
]) ?>
<?= $this->Form->end() ?>
