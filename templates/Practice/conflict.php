<?php $this->assign('title', $title ?? '回答を確認'); ?>
<div class="ui-reading card mx-auto p-3 p-md-4 align-items-start gap-2">
    <h1 class="h3"><?= h($title ?? '回答を確認') ?></h1>
    <p><?= h($answerError) ?></p>
    <?= $this->Html->link($continueLabel ?? '演習の最新状態を確認', $continueUrl, ['class' => 'btn btn-primary']) ?>
</div>
