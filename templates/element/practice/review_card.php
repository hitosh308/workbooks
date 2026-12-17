<?php
use App\Service\Practice\Practice;

$menus = [
    'incorrect' => ['不正解問題', Practice::INCORRECT_REVIEW, '復習する'],
    'unanswered' => ['未回答問題', Practice::UNANSWERED_REVIEW, '演習する'],
    'bookmarked' => ['ブックマーク', Practice::BOOKMARK_REVIEW, '復習する'],
];
?>
<article class="dashboard-panel review-card" data-review-certification="<?= h($card['setup']['certification_code']) ?>">
    <?= $this->Html->tag($level === 2 ? 'h2' : 'h3', h($card['certification']), [
        'class' => 'h5 my-learning-cert-name mb-1',
    ]) ?>
    <?php if (isset($card['exam'])) : ?>
        <p class="dashboard-context mb-3"><?= h($card['exam']) ?></p>
    <?php else : ?>
        <p class="small text-body-secondary mb-3">
            最終学習日
            <?php if ($card['last_studied_at'] !== null) : ?>
                <?php $date = (new DateTimeImmutable('@' . (int)$card['last_studied_at']))
                    ->setTimezone(new DateTimeZone('Asia/Tokyo')); ?>
                <time datetime="<?= h($date->format('Y-m-d')) ?>"><?= h($date->format('Y/m/d')) ?></time>
            <?php else : ?>
                <span aria-label="学習履歴なし">—</span>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if (isset($card['review'])) : ?>
        <div class="review-menus">
            <?php foreach ($menus as $key => [$label, $mode, $action]) : ?>
                <?php $count = $card['review'][$key]; ?>
                <div class="review-menu" data-review-mode="<?= h($mode) ?>">
                    <div class="review-menu-heading mb-2">
                        <p class="fw-semibold mb-0"><?= h($label) ?></p>
                        <p class="review-count mb-0"><strong><?= h(number_format($count)) ?></strong> 問</p>
                    </div>
                    <?php if ($count > 0) : ?>
                        <?= $this->Html->link($action, '/practice/setup?' . http_build_query($card['setup'] + [
                            'mode' => $mode,
                        ]), ['class' => 'btn btn-primary', 'aria-label' => $action . '（' . $label . '）']) ?>
                    <?php else : ?>
                        <button type="button" class="btn btn-outline-secondary" disabled>対象なし</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</article>
