<?php $this->assign('title', '演習設定'); ?>
<h1>演習設定</h1>
<p><?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
<p><?= $this->Html->link('資格・試験版を選び直す', '/certifications') ?></p>
<?php if (!empty($warning)) : ?>
    <?= $this->element('ui/message', ['message' => $warning]) ?>
<?php endif; ?>
<?php if ($this->request->getQuery('saved') === '1') : ?>
    <?= $this->element('ui/message', ['message' => '学習設定を保存しました。']) ?>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => '/learning']) ?>
<?= $this->element('ui/practice_fields', ['fields' => [
    'certification_code' => $cert, 'exam_version_code' => $exam['code'], 'mode' => 'PRACTICE',
    'operation_id' => $operation, 'actor' => $actor,
]]) ?>
<fieldset class="mb-3">
    <legend>出題分野</legend>
    <p>指定なしですべての分野。親分野を選ぶと子孫分野も含みます。</p>
    <?= $this->Form->multiCheckbox('domain_codes', array_column($domains, 'name', 'code'), [
        'value' => $settings['domain_codes'], 'hiddenField' => false,
    ]) ?>
</fieldset>
<?= $this->Ui->field('question_count', '問題数', 'select', ['options' => [5 => '5問', 10 => '10問', 20 => '20問', 50 => '50問'],
    'value' => $settings['question_count']]) ?>
<?= $this->Ui->field('order', '出題順', 'select', ['options' => ['RANDOM' => 'ランダム', 'REGISTERED' => '登録順'],
    'value' => $settings['order']]) ?>
<div class="mb-3"><?= $this->Form->control('shuffle_choices', [
    'type' => 'checkbox', 'label' => '選択肢をシャッフル', 'checked' => $settings['shuffle_choices'],
]) ?></div>
<div class="d-flex flex-wrap gap-2">
    <?= $this->element('ui/button', ['label' => '演習を開始', 'submit' => true]) ?>
    <?= $this->Form->button('設定を保存', ['class' => 'btn btn-outline-secondary',
        'formaction' => $this->Url->build('/learning-preferences/' . rawurlencode($exam['code']))]) ?>
</div>
<?= $this->Form->end() ?>
