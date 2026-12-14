<?php
$title = $review ? \App\Service\Practice\Practice::REVIEW_MODES[$mode] . 'の設定' : '演習設定';
$this->assign('title', $title);
?>
<div class="ui-reading mx-auto">
    <h1><?= h($title) ?></h1>
    <div class="practice-target">
        <div>
            <span class="small text-body-secondary">対象資格・試験版</span>
            <p class="fw-semibold mb-0"><?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
        </div>
        <?= $this->Html->link('資格を選び直す', '/certifications') ?>
    </div>
    <?php if (!empty($warning)) : ?>
        <?= $this->element('ui/message', ['message' => $warning]) ?>
    <?php endif; ?>
    <?php if ($review && $available === 0) : ?>
        <p>この試験版に出題可能な問題はありません。</p>
        </div>
        <?php return; ?>
    <?php endif; ?>
    <?php if ($review) : ?>
        <p>出題可能 <?= h($available) ?>問</p>
    <?php endif; ?>
    <?php if ($this->request->getQuery('saved') === '1') : ?>
        <?= $this->element('ui/message', ['message' => '学習設定を保存しました。']) ?>
    <?php endif; ?>
    <?= $this->Form->create(null, ['url' => '/learning', 'class' => 'card']) ?>
    <?php
    $target = ['certification_code' => $cert, 'exam_version_code' => $exam['code'], 'mode' => $mode, 'actor' => $actor];
    if ($standardReview) {
        $target['standard_review'] = '1';
    }
    $proof = $operationFields('start', $target);
    if (!$review) {
        foreach ($operationFields('preferences', $target, $exam['code']) as $name => $value) {
            $proof['preferences_' . $name] = $value;
        }
    }
    ?>
    <?= $this->element('ui/practice_fields', ['fields' => $target + $proof]) ?>
    <?php if (!$review) : ?>
    <fieldset class="practice-section">
        <legend>出題分野</legend>
        <p class="small text-body-secondary">指定なしですべての分野。親分野を選ぶと子孫分野も含みます。</p>
        <div class="practice-domains">
            <?= $this->Form->multiCheckbox('domain_codes', array_column($domains, 'name', 'code'), [
                'value' => $settings['domain_codes'], 'hiddenField' => false, 'class' => 'form-check-input',
            ]) ?>
        </div>
    </fieldset>
    <?php endif; ?>
    <fieldset class="practice-section">
        <legend>出題条件</legend>
        <div class="row row-cols-1 row-cols-sm-2">
            <?= $this->Ui->field('question_count', '問題数', 'select', ['options' => [5 => '5問', 10 => '10問', 20 => '20問', 50 => '50問'],
                'value' => $settings['question_count']]) ?>
            <?php if (!$review) : ?>
            <?= $this->Ui->field('order', '出題順', 'select', ['options' => ['RANDOM' => 'ランダム', 'REGISTERED' => '登録順'],
                'value' => $settings['order']]) ?>
            <?php else : ?>
                <p>出題順 ランダム</p>
            <?php endif; ?>
        </div>
        <div class="practice-shuffle"><?= $this->Form->control('shuffle_choices', [
            'type' => 'checkbox', 'class' => 'form-check-input', 'label' => '選択肢をシャッフル', 'checked' => $settings['shuffle_choices'],
        ]) ?></div>
    </fieldset>
    <div class="practice-section d-flex flex-wrap gap-2">
        <?= $this->element('ui/button', ['label' => '演習を開始', 'submit' => true]) ?>
        <?php if (!$review) : ?>
            <?= $this->Form->button('設定を保存', ['class' => 'btn btn-outline-secondary',
                'formaction' => $this->Url->build('/learning-preferences/' . rawurlencode($exam['code']))]) ?>
        <?php endif; ?>
    </div>
    <?= $this->Form->end() ?>
</div>
