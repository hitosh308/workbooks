<?php
$this->assign('title', '実力テスト');
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content', 'mock-test'], [
    'block' => true, 'defer' => true,
]);
$url = '/learning/' . $session['id'];
$fields = ['actor' => $actor, 'revision' => $session['revision']];
$drafts = $session['drafts'] ?? [];
$draft = $drafts[$position] ?? [];
$available = array_filter($session['slots'], static fn(array $slot): bool => !$slot['excluded']);
$answered = count(array_filter(
    array_intersect_key($drafts, $available),
    static fn(array $draft): bool => $draft['selected'] !== [],
));
$unanswered = count($available) - $answered;
?>
<?= $this->element('ui/question', [
    'title' => '実力テスト', 'position' => $position, 'total' => count($session['slots']),
    'prompt' => $question['body'], 'markdown' => $markdown,
]) ?>
<p class="practice-tally">回答済み <?= h($answered) ?>問 ／ 未回答 <?= h($unanswered) ?>問</p>
<?php if (isset($answerError)) : ?>
    <?= $this->element('ui/message', ['tone' => 'error', 'message' => $answerError]) ?>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => $url . '/draft', 'id' => 'mock-draft']) ?>
<?= $this->element('ui/practice_fields', [
    'fields' => $fields + ['position' => $position] + $operationFields('draft', ['position' => $position], $session['id']),
]) ?>
<?php $selected = $draft['selected'] ?? []; ?>
<?= $this->element('ui/choices', [
    'name' => 'selected_choice_ids', 'mode' => $question['type'] === 'MULTIPLE' ? 'multiple' : 'single',
    'legend' => $question['required'] === null ? '該当するものをすべて選んでください。'
        : sprintf('%d件選んでください。', $question['required']),
    'choices' => $question['choices'], 'choiceMarkdown' => $markdown, 'required' => false,
    'selectedValue' => $question['type'] === 'MULTIPLE' ? $selected : ($selected[0] ?? null),
]) ?>
<?= $this->element('ui/confidence', ['confidenceChoices' => [
    ['id' => 'LOW', 'label' => '低い'], ['id' => 'NORMAL', 'label' => '普通'], ['id' => 'HIGH', 'label' => '高い'],
], 'selectedValue' => $draft['confidence'] ?? null]) ?>
<div class="d-flex flex-wrap gap-2">
    <?= $this->element('ui/button', ['label' => '仮回答を保存', 'submit' => true]) ?>
    <?= $this->Form->button('回答を解除', ['name' => 'clear_draft', 'value' => '1', 'class' => 'btn btn-outline-secondary']) ?>
</div>
<?= $this->Form->end() ?>
<p class="small text-body-secondary mt-2" id="mock-unsaved" role="status">選択を変更した場合は、移動や提出の前に仮回答を保存してください。</p>
<section aria-label="問題間の移動" class="my-3">
    <?php foreach (['前の問題' => $position - 1, '次の問題' => $position + 1] as $label => $number) : ?>
        <?php if (isset($available[$number])) : ?>
            <?= $this->element('ui/practice_post', [
                'url' => $url . '/navigate', 'label' => $label, 'variant' => 'secondary',
                'operationKind' => 'navigate', 'operationTarget' => $session['id'],
                'fields' => $fields + ['position' => $number],
            ]) ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <h2 class="h5 mt-4">問題番号一覧</h2>
    <ol class="list-unstyled practice-number-list">
    <?php foreach ($session['slots'] as $number => $slot) : ?>
        <?php $state = $slot['excluded'] ? '除外' : (empty($drafts[$number]['selected']) ? '未回答' : '回答済み'); ?>
        <li data-state="<?= h($state) ?>">
            <?php if ($number === $position || $slot['excluded']) : ?>
                <span<?= $number === $position ? ' aria-current="step"' : '' ?>><?= h($number . '問目 ' . $state . ($number === $position ? '（現在）' : '')) ?></span>
            <?php else : ?>
                <?= $this->element('ui/practice_post', [
                    'url' => $url . '/navigate', 'label' => $number . '問目 ' . $state, 'variant' => 'secondary',
                    'operationKind' => 'navigate', 'operationTarget' => $session['id'],
                    'fields' => $fields + ['position' => $number],
                ]) ?>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ol>
</section>
<?php foreach (['pause' => '中断', 'terminate' => '途中終了'] as $action => $label) : ?>
    <?= $this->element('ui/practice_post', [
        'url' => $url . '/' . $action, 'label' => $label, 'variant' => 'secondary',
        'operationKind' => $action, 'operationTarget' => $session['id'], 'fields' => $fields,
    ]) ?>
<?php endforeach; ?>
<details class="border rounded-3 p-3 mt-4">
    <summary class="fw-bold">提出内容を確認</summary>
    <p class="practice-tally">回答済み <?= h($answered) ?>問 ／ 未回答 <?= h($unanswered) ?>問。提出後は回答を変更できません。</p>
    <?= $this->Form->create(null, ['url' => $url . '/submit']) ?>
    <?= $this->element('ui/practice_fields', [
        'fields' => $fields + $operationFields('submit', [], $session['id']),
    ]) ?>
    <?php if ($unanswered > 0) : ?>
        <?= $this->Form->control('confirmed_unanswered', [
            'type' => 'checkbox', 'label' => '未回答の問題があることを確認しました', 'required' => true,
        ]) ?>
    <?php endif; ?>
    <?= $this->element('ui/button', ['label' => '提出する', 'submit' => true]) ?>
    <?= $this->Form->end() ?>
</details>
