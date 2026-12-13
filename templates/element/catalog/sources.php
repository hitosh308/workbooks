<?php
use App\Service\Question\QuestionMarkdown;

$fields = [
    'category' => ['資格区分', $profile],
    'difficulty' => ['難易度', $metrics],
    'pass' => ['合格率', $metrics],
    'study' => ['勉強時間', $metrics],
    'fee' => ['受験料', $metrics],
];
$profilePublished = $profile['modified'] ?? null;
$metricsPublished = $metrics['modified'] ?? null;
?>
<section class="card p-3 p-md-4" aria-labelledby="catalog-sources">
    <h2 class="h4" id="catalog-sources">情報更新日・出典</h2>
    <?php if ($profilePublished === null && $metricsPublished === null) : ?>
        <p class="text-body-secondary mb-0">公開反映日・出典は未確認です。</p>
    <?php else : ?>
        <ul class="catalog-source-list list-unstyled mb-0">
            <?php foreach (['資格区分' => $profilePublished, '主要指標' => $metricsPublished] as $label => $modified) : ?>
                <?php if ($modified !== null) : ?>
                    <?php $date = (new DateTimeImmutable($modified, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo')); ?>
                    <li><?= h($label) ?>の公開反映日 <time datetime="<?= h($date->format('Y-m-d')) ?>"><?= h($date->format('Y年n月j日')) ?></time></li>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php foreach ($fields as $key => [$label, $row]) : ?>
                <?php if (isset($row[$key . '_checked_on'])) : ?>
                    <?php $source = (string)($row[$key . '_source_url'] ?? ''); ?>
                    <li>
                        <?= h($label) ?>の確認日 <time><?= h($row[$key . '_checked_on']) ?></time>
                        <?php if (QuestionMarkdown::isAllowedLink($source)) : ?>
                            <?= $this->Ui->externalLink($label . 'の出典', $source, class: 'catalog-source-link') ?>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
