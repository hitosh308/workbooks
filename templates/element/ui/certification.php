<article class="card catalog-cert h-100">
    <div class="card-body d-flex flex-column gap-2 p-3 p-md-4">
        <?php if (!empty($categories)) : ?>
            <ul class="list-unstyled d-flex flex-wrap gap-1 mb-0">
                <?php foreach ($categories as $id => $category) : ?>
                    <li class="catalog-tag">
                        <?php if (array_key_exists($id, $categoryIcons ?? [])) : ?>
                            <?= $this->element('category_icon', ['iconKey' => $categoryIcons[$id]]) ?>
                            <span><?= h($category) ?></span>
                        <?php else : ?>
                            <?= h($category) ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <h3 class="h5 mb-0"><?= h($name) ?></h3>
        <?php if (!empty($aliases)) : ?><p class="small text-body-secondary mb-0">略称・別名　<?= h(implode('、', $aliases)) ?></p><?php endif; ?>
        <p class="mb-0">対応試験版　<?= h($version) ?></p>
        <?php if (!empty($otherVersions)) : ?><p class="mb-0"><?= h(implode('、', $otherVersions)) ?></p><?php endif; ?>
        <div class="catalog-cert-foot mt-auto pt-3">
            <?php if ($questionCount !== null) : ?>
                <strong>収録 <?= h($questionCount) ?>問<?php if ((int)$questionCount === 0) : ?>（準備中）<?php endif; ?></strong>
            <?php endif; ?>
            <?php if (isset($url)) : ?>
                <?= $this->element('ui/button', ['label' => $linkLabel ?? '資格の詳細を見る', 'url' => $url]) ?>
            <?php endif; ?>
        </div>
    </div>
</article>
