<?php $this->assign('title', $title ?? '回答を確認'); ?>
<h1><?= h($title ?? '回答を確認') ?></h1>
<p><?= h($answerError) ?></p>
<?= $this->Html->link($continueLabel ?? '演習の最新状態を確認', $continueUrl) ?>
