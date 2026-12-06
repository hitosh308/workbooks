<?php $this->assign('title', '演習を再開'); ?>
<div class="ui-reading card mx-auto p-3 p-md-4 align-items-start gap-2">
    <h1 class="h3">演習を再開</h1>
    <p class="mb-0">演習を中断しています。</p>
    <p><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></p>
    <div class="d-flex flex-wrap gap-2">
        <?php foreach (['resume' => '再開', 'terminate' => '途中終了'] as $action => $label) : ?>
            <?= $this->element('ui/practice_post', [
                'url' => '/learning/' . $session['id'] . '/' . $action, 'label' => $label,
                'variant' => $action === 'resume' ? 'primary' : 'secondary',
                'operationKind' => $action, 'operationTarget' => $session['id'],
                'fields' => ['actor' => $actor, 'revision' => $session['revision']],
            ]) ?>
        <?php endforeach; ?>
    </div>
</div>
