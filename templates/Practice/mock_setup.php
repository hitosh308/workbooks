<?php $this->assign('title', '実力テスト設定'); ?>
<div class="ui-reading mx-auto">
    <h1>実力テスト設定</h1>
    <div class="practice-target">
        <div>
            <span class="small text-body-secondary">対象資格・試験版</span>
            <p class="fw-semibold mb-0"><?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
        </div>
    </div>
    <div class="card">
        <section class="practice-section">
            <h2 class="h5">出題条件</h2>
            <dl class="practice-rules">
                <div><dt>出題範囲・出題順</dt><dd>全分野からランダム</dd></div>
                <div><dt>配点</dt><dd>全問均等配点</dd></div>
                <div><dt>制限時間</dt><dd>なし</dd></div>
                <div><dt>合否判定</dt><dd>なし</dd></div>
            </dl>
        </section>
        <?php if (!$exam['test_enabled'] || !$available) : ?>
            <p class="practice-section mb-0"><?= $exam['test_enabled'] ? '出題できる問題がありません。' : 'この試験版では実力テストを実施できません。' ?></p>
        <?php else : ?>
            <?= $this->Form->create(null, ['url' => '/learning', 'class' => 'practice-section']) ?>
            <p>出題可能 <strong><?= h($available) ?>問</strong></p>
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
    </div>
</div>
