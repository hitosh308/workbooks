<?php
$this->assign('title', '個別問題｜' . $question['certification']);
$this->Html->meta(['rel' => 'canonical', 'link' => $this->Url->build(
    '/questions/' . rawurlencode($question['code']),
    ['fullBase' => true],
)], null, ['block' => 'meta']);
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content'], ['block' => true, 'defer' => true]);
?>
<div class="card ui-reading mx-auto p-3 p-md-4">
    <p class="small text-body-secondary"><?= h($question['certification']) ?> ／ <?= h($question['exam']) ?></p>
    <?= $this->element('ui/question', [
        'title' => '個別問題', 'position' => 1, 'total' => 1, 'prompt' => $question['body'], 'markdown' => $markdown,
        'group' => $question['group'] ?? null,
    ]) ?>
    <ol class="practice-choice-notes">
        <?php foreach ($question['choices'] as $choice) : ?>
            <li><?= $this->element('ui/question_markdown', ['text' => $choice['body'], 'markdown' => $markdown]) ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if ($bookmarked) : ?>
        <p>ブックマーク登録済み</p>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2">
        <?= $this->element('ui/practice_post', [
            'url' => '/learning', 'operationKind' => 'start', 'label' => 'この問題を解く',
            'fields' => [
                'actor' => $actor, 'mode' => 'SINGLE_QUESTION',
                'certification_code' => $version['certification_code'], 'exam_version_code' => $version['code'],
                'question_code' => $question['code'], 'question_count' => 1,
            ],
        ]) ?>
        <?= $this->element('ui/practice_post', [
            'url' => '/learning-bookmarks/' . rawurlencode($question['code']),
            'operationKind' => $bookmarked ? 'remove' : 'register', 'operationTarget' => $question['code'],
            'label' => $bookmarked ? 'ブックマーク解除' : 'ブックマーク登録', 'variant' => 'secondary',
            'fields' => ['actor' => $actor,
                'return_to' => 'individual', 'enabled' => (int)!$bookmarked],
        ]) ?>
    </div>
    <div class="practice-tools">
        <?= $this->Html->link('資格詳細に戻る', '/certifications/' . rawurlencode($version['certification_code'])) ?>
        <?php if (!\App\Service\Release\ReleaseMode::guest() && !empty($memberLogoutContext)) : ?>
            <?= $this->Html->link('この問題の誤りを報告', '/question-reports/new?' . http_build_query([
                'certification_code' => $version['certification_code'], 'exam_version_code' => $version['code'],
                'question_code' => $question['code'], 'question_version' => $question['version_no'],
            ])) ?>
        <?php endif; ?>
    </div>
</div>
