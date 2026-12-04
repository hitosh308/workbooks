<?php $this->assign('title', '実力テスト設定'); ?>
<h1>実力テスト設定</h1>
<p><?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
<p>全分野からランダムに出題します。全問均等配点で、制限時間と合否判定はありません。</p>
<?php if (!$exam['test_enabled'] || !$available) : ?>
    <p><?= $exam['test_enabled'] ? '出題できる問題がありません。' : 'この試験版では実力テストを実施できません。' ?></p>
<?php else : ?>
    <p>出題可能 <?= h($available) ?>問</p>
    <?= $this->Form->create(null, ['url' => '/learning']) ?>
    <?php $target = ['certification_code' => $cert, 'exam_version_code' => $exam['code'], 'mode' => $mode]; ?>
    <?= $this->element('ui/practice_fields', [
        'fields' => $target + ['actor' => $actor] + $operationFields('start', $target),
    ]) ?>
    <?= $this->Ui->field('question_count', '問題数', 'select', [
        'options' => [10 => '10問', 20 => '20問', 50 => '50問'],
        'value' => $exam['default_test_count'],
    ]) ?>
    <?= $this->element('ui/button', ['label' => '実力テストを開始', 'submit' => true]) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
