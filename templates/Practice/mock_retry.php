<?php $this->assign('title', '保存結果を確認できません'); ?>
<div class="ui-reading card mx-auto p-3 p-md-4 align-items-start gap-2">
    <h1 class="h3">保存結果を確認できません</h1>
    <?= $this->element('ui/message', ['tone' => 'error', 'message' => $answerError]) ?>
    <?= $this->element('ui/practice_post', [
        'url' => $retryUrl, 'label' => '同じ操作を再送する', 'fields' => $retryFields,
    ]) ?>
</div>
