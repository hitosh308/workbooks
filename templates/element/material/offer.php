<li data-material="<?= h($material['code']) ?>" data-certification="<?= h($material['certification_code']) ?>"
    data-placement="<?= h($screenId) ?>" data-edition="<?= h($material['exam_code']) ?>"
    data-provider="<?= h($link['label']) ?>">
    <?php if ($link['html'] !== null) : ?>
        楽天市場（外部サイト・別タブ）
        <?php // Materials has verified the exact source against the approved href. ?>
        <?= $link['html'] ?>
    <?php else : ?>
        <?= $this->Ui->externalLink($link['label'], $link['url'], 'sponsored noopener noreferrer') ?>
    <?php endif; ?>
</li>
