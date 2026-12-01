<?php $this->assign('title', '回答を確認'); ?>
<h1>回答を確認</h1>
<p><?= h($answerError) ?></p>
<?= $this->Html->link('演習の最新状態を確認', $continueUrl) ?>
