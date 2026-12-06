<?= $this->element('ui/document_start', ['bodyClass' => 'ui-exercise']) ?>
<header class="ui-header">
    <div class="container ui-reading py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <?= $this->element('ui/brand') ?>
                <div>
                    <strong><?= h($exercise['certification']) ?></strong>
                    <div class="text-body-secondary small"><?= h($exercise['version']) ?></div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2"><?= $this->fetch('exerciseControls') ?></div>
        </div>
        <div class="mt-3">
            <?= $this->element('ui/progress', [
                'label' => '進捗', 'completed' => $exercise['completed'], 'total' => $exercise['total'],
            ]) ?>
        </div>
    </div>
</header>
<main id="main-content" class="container ui-reading py-3 py-md-4" tabindex="-1">
    <?= $this->Flash->render() ?>
    <?= $this->fetch('content') ?>
    <?php if ($this->fetch('exerciseActions') !== '') : ?>
        <div class="d-flex flex-wrap gap-2 mt-4"><?= $this->fetch('exerciseActions') ?></div>
    <?php endif; ?>
</main>
<?= $this->element('ui/document_end') ?>
