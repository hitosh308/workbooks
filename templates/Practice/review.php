<?php
$this->assign('title', '復習メニュー');
$current = $dashboard['current'] ?? [];
$past = $dashboard['past'] ?? [];
$featured = $dashboard['featured'] ?? null;
$pastCount = count($past) + (int)($featured !== null);
$pastPageSize = 10;
$pastPages = max(1, (int)ceil(count($past) / $pastPageSize));
$pastPage = min($pastPage, $pastPages);
$state = array_filter(['sort' => $sort, 'all' => $showAll ? '1' : null]);
$reviewUrl = static function (array $parameters, string $section): string {
    $query = http_build_query($parameters);

    return '/review' . ($query ? '?' . $query : '') . '#' . $section;
};
?>
<div class="learning-dashboard my-learning review-dashboard">
    <?= $this->element('ui/heading', ['title' => '復習メニュー', 'level' => 1]) ?>
    <?php if (isset($warning)) : ?>
        <?= $this->element('ui/message', ['message' => $warning]) ?>
    <?php endif; ?>
    <?php if ($memberLogoutContext === null) : ?>
        <p class="small text-body-secondary">ゲストの学習データは利用開始から7日間、または最後の学習操作から24時間の早い方まで保持されます。</p>
    <?php endif; ?>

    <?php if ($cert !== null) : ?>
        <?php if (isset($scopedCard)) : ?>
            <?= $this->element('practice/review_card', ['card' => $scopedCard, 'level' => 2]) ?>
        <?php else : ?>
            <p>演習は準備中です。</p>
        <?php endif; ?>
        <p><?= $this->Html->link('すべての復習メニューへ', '/review') ?></p>
    <?php elseif (!$current && !$pastCount) : ?>
        <section class="dashboard-panel">
            <h2 class="h4">資格を探して学習を始める</h2>
            <p>学習を始めると、ここに復習対象が表示されます。</p>
            <?= $this->Html->link('資格を探す', '/certifications', ['class' => 'btn btn-primary']) ?>
        </section>
    <?php else : ?>
        <?php if ($current || count($past) > 1) : ?>
            <div class="my-learning-heading">
                <?php if ($current) : ?>
                    <h2 class="h4 mb-0" id="review-current">学習中の資格</h2>
                <?php endif; ?>
                <?= $this->Form->create(null, [
                    'type' => 'get',
                    'url' => '/review#' . ($current ? 'review-current' : 'review-past'),
                    'class' => 'my-learning-sort',
                ]) ?>
                <?php if ($showAll) : ?>
                    <?= $this->Form->hidden('all', ['value' => '1']) ?>
                <?php endif; ?>
                <?php if ($pastOpen) : ?>
                    <?= $this->Form->hidden('past_page', ['value' => '1']) ?>
                <?php endif; ?>
                <?= $this->Ui->field('sort', '並び替え', 'select', [
                    'value' => $sort, 'data-submit-on-change' => true,
                    'options' => ['' => '最近の学習順', 'incorrect' => '不正解問題数順'],
                ]) ?>
                <?= $this->Form->button('並び替えを適用', ['class' => 'btn btn-outline-primary']) ?>
                <?= $this->Form->end() ?>
            </div>
        <?php endif; ?>
        <?php if ($current) : ?>
            <section aria-labelledby="review-current">
                <div class="my-learning-cards">
                    <?php foreach ($showAll ? $current : array_slice($current, 0, 3) as $card) : ?>
                        <?= $this->element('practice/review_card', ['card' => $card, 'level' => 3]) ?>
                    <?php endforeach; ?>
                </div>
                <?php if (count($current) > 3) : ?>
                    <?php
                    $toggle = array_diff_key($state, ['all' => true]);
                    if (!$showAll) {
                        $toggle['all'] = '1';
                    }
                    if ($pastOpen) {
                        $toggle['past_page'] = $pastPage;
                    }
                    ?>
                    <p class="mt-3 mb-0"><?= $this->Html->link(
                        $showAll ? '上位3資格を表示' : '全件表示（' . count($current) . '資格）',
                        $reviewUrl($toggle, 'review-current'),
                        ['class' => 'btn btn-outline-primary'],
                    ) ?></p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($pastCount) : ?>
            <?php $pastLabel = '過去に学習した資格（' . $pastCount . '資格）'; ?>
            <section class="my-learning-section" id="review-past" aria-labelledby="review-past-label">
                <?php if ($featured !== null) : ?>
                    <h2 class="h4" id="review-past-label"><?= h($pastLabel) ?></h2>
                    <?= $this->element('practice/review_card', ['card' => $featured, 'level' => 3]) ?>
                <?php endif; ?>
                <?php if ($past) : ?>
                    <details class="dashboard-panel review-past" <?= $pastOpen ? 'open' : '' ?>>
                        <summary class="fw-semibold" <?= $featured === null ? 'id="review-past-label"' : '' ?>>
                            <?= h($featured === null ? $pastLabel : 'ほかの資格（' . count($past) . '資格）') ?>
                        </summary>
                        <div class="my-learning-cards mt-3">
                            <?php foreach (array_slice($past, ($pastPage - 1) * $pastPageSize, $pastPageSize) as $card) : ?>
                                <?= $this->element('practice/review_card', ['card' => $card, 'level' => 3]) ?>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($pastPages > 1) : ?>
                            <div class="mt-3">
                                <?= $this->element('ui/pagination', [
                                    'page' => $pastPage,
                                    'totalPages' => $pastPages,
                                    'label' => '過去に学習した資格のページ',
                                    'previousUrl' => $reviewUrl($state + ['past_page' => $pastPage - 1], 'review-past'),
                                    'nextUrl' => $reviewUrl($state + ['past_page' => $pastPage + 1], 'review-past'),
                                ]) ?>
                            </div>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
