<?php
$groups = [
    'books' => ['おすすめ書籍', ['REFERENCE', 'WORKBOOK']],
    'udemy' => ['Udemy講座', ['UDEMY']],
    'youtube' => ['YouTube学習動画', ['YOUTUBE']],
];
$disclosureShown = false;
foreach ($groups as $key => [$label, $types]) :
    $cards = array_filter($materials, static fn(array $material): bool => in_array($material['material_type'], $types, true));
    if (!$cards) {
        continue;
    }
    $extra = array_slice($cards, $limit);
    ?>
    <section aria-labelledby="catalog-materials-<?= h($key) ?>">
        <h2 class="h4 mb-3" id="catalog-materials-<?= h($key) ?>"><?= h($label) ?></h2>
        <?php if ($key !== 'youtube' && !$disclosureShown) : ?>
            <?php $disclosureShown = true; ?>
            <p class="small text-body-secondary">購入は任意です。学習機能は無料で利用できます。</p>
        <?php endif; ?>
        <div class="catalog-material-grid catalog-material-<?= h($key) ?>">
            <?php foreach (array_slice($cards, 0, $limit) as $material) : ?>
                <?= $this->element('material/card', compact('material', 'screenId')) ?>
            <?php endforeach; ?>
        </div>
        <?php if ($extra) : ?>
            <details class="catalog-material-more mt-2">
                <summary>さらに表示（<?= count($extra) ?>件）</summary>
                <div class="catalog-material-grid catalog-material-<?= h($key) ?> mt-2">
                    <?php foreach ($extra as $material) : ?>
                        <?= $this->element('material/card', compact('material', 'screenId')) ?>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
