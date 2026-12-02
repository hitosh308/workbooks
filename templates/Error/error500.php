<?php
$this->setLayout('error');
echo $this->element('ui/error', [
    'code' => $code, 'referenceId' => $referenceId ?? null,
    'errorDetail' => $this->request->getAttribute('memberAuthError') ? $message : null,
]);
