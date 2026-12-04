<?php $this->assign('title', '保存結果を確認できません'); ?>
<h1>保存結果を確認できません</h1>
<?= $this->element('ui/message', ['tone' => 'error', 'message' => $answerError]) ?>
<?= $this->element('ui/practice_post', [
    'url' => $retryUrl, 'label' => '同じ操作を再送する', 'fields' => $retryFields,
]) ?>
