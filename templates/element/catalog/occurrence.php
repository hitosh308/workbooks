<?php
use App\Service\Question\QuestionMarkdown;

$row = $round['row'];
$dates = $round['dates'];
$kind = $row['kind'];
$published = (new DateTimeImmutable($row['modified'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'));
$label = match ($kind) {
    'CBT' => $row['rolling'] ? '随時CBT' : 'CBT',
    'UNANNOUNCED' => '日程未発表',
    default => '定期開催',
};
?>
<div class="catalog-occurrence" data-occurrence="<?= h(json_encode($round['client'], JSON_THROW_ON_ERROR)) ?>">
    <?php if ($row['title']) : ?>
        <h3 class="h6 mb-1"><?= h($row['title']) ?></h3>
    <?php endif; ?>
    <span class="catalog-tag"><?= h($label) ?></span>
    <?php if ($kind !== 'UNANNOUNCED') : ?>
        <dl class="catalog-schedule-dates mt-2 mb-2">
            <dt><?= isset($dates['exam_ends']) ? '試験期間' : '試験日' ?></dt>
            <dd>
                <?php if (!isset($dates['exam_starts']) && !isset($dates['exam_ends'])) : ?>
                    <?= $row['rolling'] ? '随時' : '未確認' ?>
                <?php else : ?>
                    <?php if (isset($dates['exam_starts'])) : ?>
                        <time datetime="<?= h($dates['exam_starts']['iso']) ?>"><?= h($dates['exam_starts']['label']) ?></time>
                    <?php endif; ?>
                    <?php if (isset($dates['exam_ends'])) : ?>
                        〜 <time datetime="<?= h($dates['exam_ends']['iso']) ?>"><?= h($dates['exam_ends']['label']) ?></time>
                    <?php endif; ?>
                <?php endif; ?>
            </dd>
            <?php if (!$row['rolling']) : ?>
                <?php foreach (['apply_starts' => '申込開始', 'apply_deadline' => '申込期限'] as $key => $name) : ?>
                    <dt><?= h($name) ?></dt>
                    <dd>
                        <?php if (isset($dates[$key])) : ?>
                            <time datetime="<?= h($dates[$key]['iso']) ?>"><?= h($dates[$key]['label']) ?></time>
                        <?php else : ?>
                            未確認
                        <?php endif; ?>
                    </dd>
                <?php endforeach; ?>
            <?php endif; ?>
        </dl>
        <p class="mb-2">
            <strong data-reception><?= h($round['status']) ?></strong>
            <span class="catalog-countdown ms-1" data-countdown <?= $round['countdown'] === null ? 'hidden' : '' ?>><?= h($round['countdown']) ?></span>
        </p>
    <?php endif; ?>
    <?php if (QuestionMarkdown::isAllowedLink($row['official_url'])) : ?>
        <?= $this->Ui->externalLink('公式試験案内', $row['official_url'], class: 'catalog-source-link') ?>
    <?php endif; ?>
    <p class="small text-body-secondary mb-0">
        日程の確認日 <time><?= h($row['checked_on']) ?></time>
        <span class="d-block">公開反映日 <time datetime="<?= h($published->format('Y-m-d')) ?>"><?= h($published->format('Y年n月j日')) ?></time></span>
    </p>
</div>
