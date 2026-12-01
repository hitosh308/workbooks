<?php foreach ($fields as $name => $value) : ?>
    <?php if (is_array($value)) : ?>
        <?php foreach ($value as $index => $item) : ?>
            <?= $this->Form->hidden($name . '.' . $index, ['value' => $item]) ?>
        <?php endforeach; ?>
    <?php elseif ($value !== null) : ?>
        <?= $this->Form->hidden($name, ['value' => is_bool($value) ? (int)$value : $value]) ?>
    <?php endif; ?>
<?php endforeach; ?>
