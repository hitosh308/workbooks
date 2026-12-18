<?php
$this->assign('adminReauth', '1');
echo $this->Form->button($label, [
    'type' => 'button',
    'disabled' => true,
    'aria-haspopup' => 'dialog',
    'data-admin-reauth' => '',
    'data-reauth-target' => $target ?? '',
] + ($options ?? []));
