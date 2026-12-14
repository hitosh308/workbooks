<?php $this->assign('title', '演習対象の確認'); ?>
<div class="ui-reading card mx-auto p-3 p-md-4 align-items-start gap-2">
    <h1 class="h3">演習対象の確認</h1>
    <p><?= h($message) ?></p>
    <?= $this->element('ui/button', ['label' => '資格詳細へ', 'url' => $qualificationUrl]) ?>
</div>
