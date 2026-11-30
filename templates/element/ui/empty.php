<section class="ui-empty p-4">
    <?= $this->element('ui/heading', ['level' => 2, 'title' => $title, 'description' => $description ?? '']) ?>
    <?php if (isset($url, $actionLabel)) : ?>
        <?= $this->element('ui/button', ['label' => $actionLabel, 'url' => $url, 'variant' => 'secondary']) ?>
    <?php endif; ?>
</section>
