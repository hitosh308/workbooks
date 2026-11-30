<?php
$label = ($bookmarked ?? false) ? 'ブックマークを解除' : 'ブックマークに追加';
?>
<?php if (isset($url)) : ?>
    <?= $this->Form->create(null, ['url' => $url, 'class' => 'd-inline-block']) ?>
    <?= $this->element('ui/button', ['label' => $label, 'variant' => 'secondary', 'submit' => true]) ?>
    <?= $this->Form->end() ?>
<?php else : ?>
    <?= $this->element('ui/button', ['label' => $label, 'variant' => 'secondary', 'disabled' => true]) ?>
<?php endif; ?>
