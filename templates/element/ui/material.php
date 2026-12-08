<?php
if (
    $this->getLayout() !== 'default' || ($inExercise ?? false)
    || !in_array($screenId ?? '', ['S005', 'S006', 'S011', 'S014'], true)
) {
    return;
}
?>
<article class="card ui-material">
    <div class="card-body d-flex flex-wrap gap-3 p-3 p-md-4">
        <?php if (!empty($book['image_id'])) : ?>
            <img src="/materials/<?= (int)$book['exam'] ?>/<?= (int)$book['id'] ?>/image" alt="<?= h($book['alt_text']) ?>" class="ui-material-image" loading="lazy">
        <?php elseif (!empty($image) && str_starts_with($image, 'img/') && !empty($imageAlt)) : ?>
            <?= $this->Html->image('/' . $image, ['alt' => $imageAlt, 'class' => 'ui-material-image']) ?>
        <?php else : ?>
            <div class="ui-material-image" aria-hidden="true">教材</div>
        <?php endif; ?>
        <div class="ui-material-copy">
            <p class="small fw-semibold text-body-secondary mb-1">広告・アフィリエイトリンク</p>
            <h3 class="h5"><?= h($name) ?></h3>
            <p class="small text-body-secondary mb-2"><?= h($certification) ?> <?= h($version) ?> 対応</p>
            <p class="mb-2"><?= h($description) ?></p>
            <p class="small mb-2">購入は任意です。学習機能は無料で利用できます。</p>
            <?php if (isset($book)) : ?>
                <p><?= h(implode(' ／ ', array_filter([$book['material_type'] === 'REFERENCE' ? '参考書' : '問題集',
                    $book['publisher'], $book['edition'], $book['isbn'] ? 'ISBN ' . $book['isbn'] : '']))) ?></p>
                <p><?= h($book['learning_purpose']) ?></p>
                <p class="small">紹介料は採点・解説・学習分析に影響しません。</p>
                <ul><?php foreach ($book['links'] as $link) : ?>
                    <li data-material="<?= h($book['code']) ?>" data-certification="<?= h($book['certification_code']) ?>"
                        data-placement="<?= h($screenId) ?>" data-edition="<?= h($book['exam_code']) ?>"
                        data-provider="<?= h($link['label']) ?>">
                        <?php if ($link['html'] !== null) : ?>
                            楽天市場（外部サイト・別タブ）
                            <?php // Materials has verified the exact source against the approved href. ?>
                            <?= $link['html'] ?>
                        <?php else : ?>
                            <?= $this->Html->link($link['label'], $link['url'], ['target' => '_blank',
                                'rel' => 'sponsored noopener noreferrer']) ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?></ul>
            <?php elseif ($this->Ui->isHttpsUrl($url ?? '')) : ?>
                <?= $this->Html->link('教材の詳細を見る（外部サイト・別タブ）', $url, [
                    'class' => 'btn btn-outline-secondary',
                    'target' => '_blank',
                    'rel' => 'sponsored noopener noreferrer',
                ]) ?>
            <?php endif; ?>
        </div>
    </div>
</article>
