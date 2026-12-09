<?php
$multiple = ($mode ?? 'single') === 'multiple';
$showResult = ($showResult ?? false) === true;
$inputOptions = ['class' => 'form-check-input'];
if ($showResult) {
    $selected = array_column(array_filter($choices, static fn(array $choice): bool => $choice['selected']), 'id');
    $inputOptions += ['disabled' => true, 'secure' => false, 'value' => $multiple ? $selected : ($selected[0] ?? '')];
} elseif (isset($selectedValue)) {
    $inputOptions['value'] = $selectedValue;
}
?>
<fieldset class="mb-3 ui-choices<?= !empty($compact) ? ' practice-confidence' : '' ?>">
    <legend><?= h($legend) ?></legend>
    <?php if (isset($choiceMarkdown)) : ?>
        <?php foreach ($choices as $index => $choice) : ?>
            <?php
            $descriptionId = 'question-choice-' . $choice['id'];
            $option = [$choice['id'] => sprintf('選択肢 %d', $index + 1)];
            $class = 'question-choice';
            $describedBy = $descriptionId;
            if ($showResult) {
                $class .= ' question-choice-result';
                if ($choice['is_correct']) {
                    $class .= ' border-success-subtle bg-success-subtle';
                } elseif ($choice['selected']) {
                    $class .= ' border-danger-subtle bg-danger-subtle';
                }
                $describedBy .= ' ' . $descriptionId . '-result';
            }
            $attributes = ['aria-describedby' => $describedBy, 'hiddenField' => false] + $inputOptions;
            ?>
            <div class="<?= h($class) ?>">
                <?php if ($multiple) : ?>
                    <?= $this->Form->multiCheckbox($name, $option, $attributes) ?>
                <?php else : ?>
                    <?= $this->Form->radio($name, $option, $attributes + ['required' => $required ?? false]) ?>
                <?php endif; ?>
                <?= $this->element('ui/question_markdown', [
                    'markdown' => $choiceMarkdown, 'text' => $choice['body'], 'id' => $descriptionId,
                ]) ?>
                <?php if ($showResult) : ?>
                    <div class="question-choice-feedback d-flex flex-wrap gap-2 small" id="<?= h($descriptionId) ?>-result">
                        <span class="fw-semibold <?= $choice['is_correct'] ? 'text-success-emphasis'
                            : ($choice['selected'] ? 'text-danger-emphasis' : 'text-body-secondary') ?>">
                            <?= $choice['is_correct'] ? '○ 正解' : '× 不正解' ?>
                        </span>
                        <?php if ($choice['selected']) : ?>
                            <span class="badge text-bg-light border">あなたの回答</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php else : ?>
        <?php $options = array_column($choices, 'label', 'id'); ?>
        <?php if ($multiple) : ?>
            <?= $this->Form->multiCheckbox($name, $options, $inputOptions) ?>
        <?php else : ?>
            <?= $this->Form->radio($name, $options, $inputOptions + ['required' => $required ?? false]) ?>
        <?php endif; ?>
    <?php endif; ?>
</fieldset>
