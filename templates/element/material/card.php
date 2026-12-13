<?php
$book = in_array($material['material_type'], ['REFERENCE', 'WORKBOOK'], true);
$video = $material['material_type'] === 'YOUTUBE';
$creator = $book ? $material['publisher'] : $material['presenter_name'];
$seconds = (int)$material['duration_seconds'];
$duration = null;
if ($seconds > 0 && $material['checked_on'] !== null && $material['checked_on'] <= $material['today']) {
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $duration = $hours > 0 ? $hours . '時間' : '';
    if ($minutes > 0) {
        $duration .= $minutes . '分';
    }
    if ($seconds % 60 > 0) {
        $duration .= ($seconds % 60) . '秒';
    }
}
$placeholder = '/img/material-placeholder.png';
$image = $placeholder;
$resultCard = isset($materialImageBase);
if ($material['image_id'] !== null) {
    $image = $resultCard
        ? $materialImageBase . (int)$material['id'] . '/image'
        : '/materials/' . (int)$material['exam'] . '/' . (int)$material['id'] . '/image?surface=' . $screenId;
}
?>
<article class="card catalog-material">
    <img class="catalog-material-image" src="<?= h($image) ?>" alt="<?= h($material['alt_text'] ?? '') ?>" loading="lazy"
        <?php if ($resultCard && $image !== $placeholder) : ?>
            data-image-fallback="<?= h($placeholder) ?>"
        <?php endif; ?>>
    <div class="catalog-material-body">
        <?php if ($resultCard) : ?>
            <p class="small fw-semibold mb-1"><?= $book ? '書籍' : ($video ? 'YouTube学習動画' : 'Udemy講座') ?></p>
        <?php endif; ?>
        <?php if ($material['links']) : ?>
            <p class="small fw-semibold text-body-secondary mb-1">広告・アフィリエイトリンク</p>
        <?php endif; ?>
        <h3 class="h5"><?= h($material['title']) ?></h3>
        <p class="small text-body-secondary mb-2">
            <?= h($material['version']) ?> 対応
            <?php if ($creator) : ?><span class="d-block"><?= h($creator) ?></span><?php endif; ?>
            <?php if ($book && $material['edition']) : ?><span class="d-block"><?= h($material['edition']) ?></span><?php endif; ?>
            <?php if ($book && $material['isbn']) : ?><span class="d-block">ISBN <?= h($material['isbn']) ?></span><?php endif; ?>
            <?php if ($duration !== null) : ?>
                <span class="d-block"><?= $video ? '再生時間' : '学習時間' ?> <?= h($duration) ?></span>
            <?php endif; ?>
        </p>
        <?php if ($material['description'] !== '') : ?><p class="mb-2"><?= h($material['description']) ?></p><?php endif; ?>
        <?php if ($material['learning_purpose']) : ?><p class="small mb-2"><?= h($material['learning_purpose']) ?></p><?php endif; ?>
        <?php if ($video) : ?>
            <?= $this->Ui->externalLink('YouTubeで視聴（無料）', $material['canonical_url'], class: 'catalog-source-link') ?>
        <?php elseif ($material['links']) : ?>
            <ul class="catalog-offers list-unstyled mb-0">
                <?php foreach ($material['links'] as $link) : ?>
                    <?= $this->element('material/offer', compact('material', 'screenId', 'link')) ?>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <?= $this->Ui->externalLink(
                $book ? '出版社・商品ページで詳細を見る' : 'Udemyで講座の詳細を見る',
                $material['canonical_url'],
                class: 'catalog-source-link',
            ) ?>
        <?php endif; ?>
    </div>
</article>
