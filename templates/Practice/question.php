<?php
$this->assign('title', $explaining ? '正解・解説' : '問題演習');
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content'], ['block' => true, 'defer' => true]);
$this->Html->script('practice-bookmark', ['block' => true, 'defer' => true]);
if (!$explaining) {
    $this->Html->script('practice-navigation', ['block' => true, 'defer' => true]);
}
$learningUrl = '/learning/' . $session['id'];
$fields = ['actor' => $actor, 'revision' => $session['revision']];
$questionNavigation = compact('navigation', 'session', 'actor', 'exerciseUrl');
$active = $session['status'] === 'IN_PROGRESS';
$earlierCompletedAnswer = $session['status'] === 'COMPLETED' && $session['position'] !== $position
    && $session['mode'] !== \App\Service\Practice\Practice::MOCK_TEST;
$this->start('exerciseControls');
if ($active) {
    foreach (['pause' => '中断', 'terminate' => '途中終了'] as $action => $label) {
        echo $this->element('ui/practice_post', [
            'url' => $learningUrl . '/' . $action, 'label' => $label, 'variant' => 'secondary',
            'operationKind' => $action, 'operationTarget' => $session['id'],
            'fields' => $fields,
        ]);
    }
} elseif ($session['status'] === 'PAUSED') {
    echo $this->element('ui/practice_post', [
        'url' => $learningUrl . '/resume', 'label' => '再開',
        'operationKind' => 'resume', 'operationTarget' => $session['id'],
        'fields' => $fields,
    ]);
}
$this->end();
?>
<?= $this->element('ui/question', [
    'title' => $explaining ? '正解・解説' : '問題演習', 'position' => $position,
    'total' => $exercise['total'], 'prompt' => $question['body'], 'markdown' => $markdown,
    'group' => $question['group'] ?? null,
    'questionNavigation' => $questionNavigation,
    'bookmark' => ['code' => $question['code'], 'bookmarked' => $bookmarked, 'actor' => $actor,
        'sessionId' => $session['id'], 'position' => $position,
        'reviewPosition' => $explaining && $session['status'] === 'COMPLETED' ? $position : null,
        'reviewUrl' => $earlierCompletedAnswer ? $exerciseUrl . '/explanation/' . $position : null],
]) ?>
<?php if (!$explaining) : ?>
    <?php if (isset($answerError)) : ?>
        <?= $this->element('ui/message', ['tone' => 'error', 'message' => $answerError]) ?>
    <?php endif; ?>
    <?= $this->Form->create(null, ['url' => $learningUrl . '/answer', 'id' => 'question-answer']) ?>
    <?php $proof = isset($retry)
        ? array_intersect_key($retry, ['answer_id' => true, 'operation_context' => true])
        : $operationFields('answer', ['position' => $position], $session['id']); ?>
    <?= $this->element('ui/practice_fields', ['fields' => $fields + ['position' => $position] + $proof]) ?>
    <?= $this->element('ui/choices', [
        'name' => 'selected_choice_ids', 'mode' => $question['type'] === 'MULTIPLE' ? 'multiple' : 'single',
        'legend' => $question['required'] === null ? '該当するものをすべて選んでください。'
            : sprintf('%d件選んでください。', $question['required']),
        'choices' => $question['choices'], 'choiceMarkdown' => $markdown, 'required' => true,
        'selectedValue' => $question['type'] === 'MULTIPLE' ? ($retry['selected_choice_ids'] ?? [])
            : ($retry['selected_choice_ids'][0] ?? null),
    ]) ?>
    <?= $this->element('ui/confidence', ['confidenceChoices' => [
        ['id' => 'LOW', 'label' => '低い'], ['id' => 'NORMAL', 'label' => '普通'], ['id' => 'HIGH', 'label' => '高い'],
    ], 'selectedValue' => $retry['confidence'] ?? null]) ?>
    <?= $this->element('ui/button', ['label' => '回答する', 'submit' => true]) ?>
    <?= $this->Form->end() ?>
<?php else : ?>
    <?= $this->element('ui/choices', [
        'name' => 'selected_choice_ids', 'mode' => $question['type'] === 'MULTIPLE' ? 'multiple' : 'single',
        'legend' => '選択肢', 'choices' => $explanation['choices'], 'choiceMarkdown' => $markdown,
        'showResult' => true,
    ]) ?>
    <?= $this->element('ui/explanation', [
        'confirmed' => true, 'status' => match ($explanation['correct']) { true => 'correct', false => 'incorrect', null => 'unanswered' },
        'explanation' => $explanation['explanation'], 'sources' => $explanation['sources'], 'markdown' => $markdown,
        'versionContext' => $question['exam'] . ' / 問題版 ' . $explanation['version_no']
            . ' / 問題検証日 '
            . (new DateTimeImmutable($explanation['verified_date']))->setTimezone(new DateTimeZone('Asia/Tokyo'))
                ->format('Y年n月j日'),
    ]) ?>
    <h2 class="h5 mt-4">選択肢別の解説</h2>
    <ol class="practice-choice-notes">
        <?php foreach ($explanation['choices'] as $choice) : ?>
            <li class="<?= $choice['is_correct'] ? 'practice-correct-choice' : '' ?>">
                <p class="small fw-semibold mb-2">
                    <?= $choice['selected'] ? '選択済み' : '未選択' ?> ／
                    <?= $choice['is_correct'] ? '正しい選択肢' : '誤った選択肢' ?>
                </p>
                <?= $this->element('ui/question_markdown', ['text' => $choice['body'], 'markdown' => $markdown]) ?>
                <div class="border-top pt-2">
                    <?= $this->element('ui/question_markdown', ['text' => $choice['explanation'], 'markdown' => $markdown]) ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php foreach ($videos as $index => $url) : ?>
        <button type="button" class="btn btn-outline-secondary my-2" data-question-video="<?= h($url) ?>">
            <?= count($videos) === 1 ? '解説動画を読み込む' : '解説動画 ' . ($index + 1) . ' を読み込む' ?>
        </button>
    <?php endforeach; ?>
<?php endif; ?>
<?= $this->element('ui/practice_navigation', $questionNavigation + ['placement' => 'bottom']) ?>
<?php if ($session['mode'] === \App\Service\Practice\Practice::MOCK_TEST && $navigation['next'] !== null) : ?>
    <?= $this->element('ui/button', ['label' => '演習結果を見る', 'url' => $exerciseUrl . '/result']) ?>
<?php endif; ?>
<?php if (!\App\Service\Release\ReleaseMode::guest() && $explaining && !empty($memberLogoutContext)) : ?>
    <div class="practice-tools">
        <?= $this->Html->link('この問題の誤りを報告', '/question-reports/new?' . http_build_query([
            'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
            'question_code' => $question['code'], 'question_version' => $question['version_no'],
            'return_to' => $this->getRequest()->getPath(),
        ])) ?>
    </div>
<?php endif; ?>
