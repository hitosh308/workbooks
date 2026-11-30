<?php
$this->assign('title', '問題演習プレビュー');
$this->set('exercise', [
    'certification' => 'ITパスポート', 'version' => '2026年度版', 'completed' => 2, 'total' => 10,
]);
$this->start('exerciseControls');
echo $this->element('ui/confirm', [
    'id' => 'pause', 'label' => '中断', 'title' => '演習を中断しますか？',
    'description' => '現在の位置で演習を中断する操作の表示例です。',
]);
echo $this->element('ui/confirm', [
    'id' => 'finish', 'label' => '終了', 'title' => '演習を終了しますか？',
    'description' => '演習を終了する操作の表示例です。', 'danger' => true,
]);
$this->end();
?>
<?= $this->element('ui/question', [
    'title' => '問題演習',
    'position' => 3,
    'total' => 10,
    'prompt' => '情報セキュリティの三要素のうち、許可された利用者だけが情報にアクセスできる性質はどれですか。',
]) ?>
<div class="card">
    <div class="card-body p-3 p-md-4">
        <?= $this->Form->create(null, ['id' => 'sample-answer']) ?>
        <?= $this->element('ui/choices', [
            'name' => 'choice', 'legend' => '1つ選択してください', 'required' => true,
            'choices' => [
                ['id' => 'a', 'label' => '機密性'],
                ['id' => 'b', 'label' => '完全性'],
                ['id' => 'c', 'label' => '可用性'],
            ],
        ]) ?>
        <?= $this->element('ui/confidence') ?>
        <?= $this->Form->end() ?>
    </div>
</div>
<?php $this->start('exerciseActions'); ?>
<?= $this->element('ui/button', ['label' => '回答する', 'submit' => true, 'formId' => 'sample-answer', 'disabled' => true]) ?>
<?= $this->element('ui/bookmark') ?>
<?php $this->end(); ?>
