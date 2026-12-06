<?php
$multiple = ($mode ?? 'single') === 'multiple';
$inputOptions = ['class' => 'form-check-input'];
if (isset($selectedValue)) {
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
            $attributes = ['aria-describedby' => $descriptionId, 'hiddenField' => false] + $inputOptions;
            ?>
            <div class="question-choice">
                <?php if ($multiple) : ?>
                    <?= $this->Form->multiCheckbox($name, $option, $attributes) ?>
                <?php else : ?>
                    <?= $this->Form->radio($name, $option, $attributes + ['required' => $required ?? false]) ?>
                <?php endif; ?>
                <?= $this->element('ui/question_markdown', [
                    'markdown' => $choiceMarkdown, 'text' => $choice['body'], 'id' => $descriptionId,
                ]) ?>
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
