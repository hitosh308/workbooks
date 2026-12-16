<?php $this->assign('title', $subtitle); ?>
<?= $this->element('admin_certification_header', [
    'qualification' => $cert ?? null, 'edition' => $exam ?? null, 'subtitle' => $subtitle, 'tab' => $tab,
]) ?>
<?php if (isset($exam)) : ?>
    <?= $this->element('admin_certification_edition', ['edition' => $exam]) ?>
<?php endif; ?>
<?php if (isset($cert)) : ?>
    <h2 class="h4">操作を完了できませんでした</h2>
<?php else : ?>
    <h1>操作を完了できませんでした</h1>
<?php endif; ?>
<p class="alert alert-danger" role="alert"><?= h($message) ?></p>
<p><?= $this->Html->link('入力画面を開き直す', $retry) ?></p>
