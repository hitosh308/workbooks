<?php
$class = 'btn ' . match ($variant ?? 'primary') {
    'secondary' => 'btn-outline-secondary',
    'danger' => 'btn-danger',
    default => 'btn-primary',
};
$class = trim($class . ' ' . ($buttonClass ?? ''));
$title = isset($iconPath) ? $this->element('ui/navigation_icon', ['path' => $iconPath, 'label' => $label]) : $label;
if (isset($url)) {
    echo $this->Html->link($title, $url, ['class' => $class, 'escapeTitle' => !isset($iconPath)]);
} else {
    echo $this->Form->button($title, [
        'class' => $class,
        'escapeTitle' => !isset($iconPath),
        'type' => ($submit ?? false) ? 'submit' : 'button',
        'disabled' => $disabled ?? false,
        'form' => $formId ?? null,
    ]);
}
