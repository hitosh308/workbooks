<div class="ui-question">
    <p class="small text-body-secondary mb-2">第<?= h($position) ?>問 / <?= h($total) ?>問</p>
    <h1><?= h($title ?? '問題') ?></h1>
    <?php if (isset($markdown)) : ?>
        <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $prompt]) ?>
    <?php else : ?>
        <p class="ui-prose mb-4"><?= h($prompt) ?></p>
    <?php endif; ?>
</div>
