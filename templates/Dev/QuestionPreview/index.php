<?php
$this->assign('title', '問題・採点プレビュー');
$this->set('exercise', [
    'certification' => $question['certification'], 'version' => $question['exam'],
    'completed' => (int)($result !== null), 'total' => 1,
]);
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content'], ['block' => true, 'defer' => true]);
?>
<nav aria-label="検証シナリオ" class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach ($examples as $key => $label) : ?>
        <?= $this->Html->link($label, ['_name' => 'question-preview', 'example' => $key], [
            'class' => $key === $example ? 'btn btn-sm btn-secondary' : 'btn btn-sm btn-outline-secondary',
            'aria-current' => $key === $example ? 'page' : null,
        ]) ?>
    <?php endforeach; ?>
</nav>
<p class="small text-body-secondary">開発専用のダミー問題です。回答は検証用セッションに模擬保存します。</p>
<?= $this->element('ui/question', [
    'title' => $examples[$example], 'position' => 1, 'total' => 1, 'prompt' => $question['body'],
    'markdown' => $markdown,
]) ?>
<?php if ($error !== null) : ?>
    <?= $this->element('ui/message', ['tone' => 'error', 'message' => $error]) ?>
<?php endif; ?>
<?php if ($notice !== null) : ?>
    <?= $this->element('ui/message', ['message' => $notice]) ?>
<?php endif; ?>
<?php if (!$locked) : ?>
    <div class="card mb-3">
        <div class="card-body p-3 p-md-4">
            <?= $this->Form->create(null, ['id' => 'question-answer']) ?>
            <?= $this->element('ui/choices', [
                'name' => 'selected', 'mode' => $question['type'] === 'MULTIPLE' ? 'multiple' : 'single',
                'legend' => $question['required'] === null ? '該当するものをすべて選んでください。'
                    : sprintf('%d件選んでください。', $question['required']),
                'choices' => $question['choices'], 'choiceMarkdown' => $markdown, 'required' => true,
            ]) ?>
            <?= $this->element('ui/confidence', ['confidenceChoices' => [
                ['id' => 'LOW', 'label' => '低い'],
                ['id' => 'NORMAL', 'label' => '普通'],
                ['id' => 'HIGH', 'label' => '高い'],
            ]]) ?>
            <?= $this->element('ui/button', ['label' => '回答する', 'submit' => true]) ?>
            <?= $this->Form->end() ?>
        </div>
    </div>
<?php endif; ?>
<?php if ($result !== null) : ?>
    <?= $this->element('ui/explanation', [
        'confirmed' => true, 'status' => $result['correct'] ? 'correct' : 'incorrect',
        'explanation' => $result['explanation'], 'sources' => $result['sources'], 'markdown' => $explanationMarkdown,
        'versionContext' => $question['exam'] . ' / 問題版 ' . $result['version_no']
            . ($result['verified_date'] === null ? ' / 検証日未登録' : ' / 検証日 ' . $result['verified_date']),
    ]) ?>
    <section class="card mt-3">
        <div class="card-body">
            <h2 class="h5">選択肢別の解説</h2>
            <ol class="mb-0">
                <?php foreach ($result['choices'] as $choice) : ?>
                    <li>
                        <p class="mb-1 fw-semibold">
                            <?= $choice['selected'] ? '選択済み' : '未選択' ?>
                            / <?= $choice['is_correct'] ? '正しい選択肢' : '誤った選択肢' ?>
                        </p>
                        <?= $this->element('ui/question_markdown', ['text' => $choice['body'], 'markdown' => $markdown]) ?>
                        <?= $this->element('ui/question_markdown', [
                            'text' => $choice['explanation'], 'markdown' => $explanationMarkdown,
                        ]) ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>
    <section class="card mt-3">
        <div class="card-body">
            <h2 class="h5">解説動画</h2>
            <?php if ($videoUrl !== null) : ?>
                <button type="button" class="btn btn-outline-primary" data-question-video="<?= h($videoUrl) ?>">
                    外部動画を読み込む
                </button>
                <p class="small mt-2 mb-0">再生できない場合も、上の解説を確認できます。</p>
            <?php else : ?>
                <p class="mb-0">外部動画は無効です。</p>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
