<button type="button" class="btn <?= ($danger ?? false) ? 'btn-danger' : 'btn-outline-secondary' ?>"
        data-dialog="<?= h($id) ?>" hidden><?= h($label) ?></button>
<dialog id="<?= h($id) ?>" aria-labelledby="<?= h($id) ?>-title" aria-describedby="<?= h($id) ?>-description">
    <h2 id="<?= h($id) ?>-title"><?= h($title) ?></h2>
    <p id="<?= h($id) ?>-description"><?= h($description) ?></p>
    <div class="d-flex flex-wrap gap-2">
        <form method="dialog">
            <button class="btn btn-outline-secondary" autofocus>キャンセル</button>
        </form>
        <?php if (isset($url)) : ?>
            <?= $this->Form->create(null, ['url' => $url]) ?>
            <?= $this->element('ui/button', [
                'label' => $label, 'variant' => ($danger ?? false) ? 'danger' : 'primary', 'submit' => true,
            ]) ?>
            <?= $this->Form->end() ?>
        <?php else : ?>
            <form method="dialog">
                <?= $this->element('ui/button', [
                    'label' => $label, 'variant' => ($danger ?? false) ? 'danger' : 'primary', 'submit' => true,
                ]) ?>
            </form>
        <?php endif; ?>
    </div>
</dialog>
