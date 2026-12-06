<div class="ui-question">
    <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-3">
        <h1 class="h4 mb-0"><?= h($title ?? '問題') ?></h1>
        <p class="practice-position mb-0">第<?= h($position) ?>問 / <?= h($total) ?>問</p>
    </div>
    <?php if (isset($markdown)) : ?>
        <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $prompt]) ?>
    <?php else : ?>
        <p class="ui-prose mb-4"><?= h($prompt) ?></p>
    <?php endif; ?>
</div>
