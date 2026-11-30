<?php
$class = 'btn ' . match ($variant ?? 'primary') {
    'secondary' => 'btn-outline-secondary',
    'danger' => 'btn-danger',
    default => 'btn-primary',
};
if (isset($url)) {
    echo $this->Html->link($label, $url, ['class' => $class]);
} else {
    echo $this->Form->button($label, [
        'class' => $class,
        'type' => ($submit ?? false) ? 'submit' : 'button',
        'disabled' => $disabled ?? false,
        'form' => $formId ?? null,
    ]);
}
