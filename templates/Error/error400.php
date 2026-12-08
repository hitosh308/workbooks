<?php
$this->setLayout('error');
echo $this->element('ui/error', [
    'code' => $code, 'referenceId' => $referenceId ?? null,
    'errorDetail' => $this->request->getAttribute('practiceSafeError') ? $message : null,
]);
?>
<?php if ($this->request->getAttribute('memberAuthError') && in_array($code, [401, 403], true)) : ?>
    <?php if (!\App\Service\Release\ReleaseMode::guest()) : ?>
    <p class="text-center"><?= $this->Html->link('ログイン画面へ', '/account/login') ?></p>
    <?php endif; ?>
<?php endif; ?>
