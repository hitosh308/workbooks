<?php $this->assign('title', '演習を再開'); ?>
<h1>演習を再開</h1>
<p><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></p>
<div class="d-flex gap-2">
    <?php foreach (['resume' => '再開', 'terminate' => '途中終了'] as $action => $label) : ?>
        <?= $this->element('ui/practice_post', [
            'url' => '/learning/' . $session['id'] . '/' . $action, 'label' => $label,
            'fields' => ['actor' => $actor, 'revision' => $session['revision'], 'operation_id' => \Cake\Utility\Text::uuid()],
        ]) ?>
    <?php endforeach; ?>
</div>
