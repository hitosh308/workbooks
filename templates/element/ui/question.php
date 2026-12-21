<div class="ui-question">
    <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-3<?= isset($bookmark) ? ' practice-question-heading' : '' ?>">
        <h1 class="h4 mb-0"><?= h($title ?? '問題') ?></h1>
        <?php if (isset($bookmark)) : ?>
            <div class="practice-question-actions">
                <p class="practice-position mb-0">第<?= h($position) ?>問 / <?= h($total) ?>問</p>
                <?= $this->element('ui/practice_bookmark', $bookmark) ?>
            </div>
        <?php else : ?>
            <p class="practice-position mb-0">第<?= h($position) ?>問 / <?= h($total) ?>問</p>
        <?php endif; ?>
    </div>
    <?php if (isset($bookmark)) : ?>
        <p id="practice-bookmark-error" class="practice-bookmark-error" role="alert"></p>
    <?php endif; ?>
    <?php if (isset($questionNavigation)) : ?>
        <?= $this->element('ui/practice_navigation', $questionNavigation + [
            'placement' => 'top', 'spaceForBookmarkTooltip' => isset($bookmark),
        ]) ?>
    <?php endif; ?>
    <?php if (isset($group)) : ?>
        <?= $this->element('ui/question_group', compact('group', 'markdown')) ?>
    <?php endif; ?>
    <?php if (isset($markdown)) : ?>
        <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $prompt]) ?>
    <?php else : ?>
        <p class="ui-prose mb-4"><?= h($prompt) ?></p>
    <?php endif; ?>
</div>
