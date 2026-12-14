<?php
$title = $listing ? 'ブックマーク一覧' : '復習メニュー';
$this->assign('title', $title);
$path = $listing ? '/review/bookmarks' : '/review';
$query = $selection ? '?' . http_build_query($selection) : '';
$setupSelection = $standardReview && $exam
    ? $selection + ['exam_version_code' => $exam['code'], 'standard_review' => '1']
    : $selection;
?>
<div class="learning-dashboard">
    <h1><?= h($title) ?></h1>
    <?php if (isset($warning)) : ?>
        <?= $this->element('ui/message', ['message' => $warning]) ?>
    <?php endif; ?>
    <?php if ($memberLogoutContext === null) : ?>
        <p class="small text-body-secondary">ゲストの学習データは利用開始から7日間、または最後の学習操作から24時間の早い方まで保持されます。</p>
    <?php endif; ?>
    <section class="dashboard-panel">
        <?php if ($exam) : ?>
            <p class="dashboard-context">対象資格・試験版　<?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
        <?php endif; ?>
        <details <?= $exam ? '' : 'open' ?>>
            <summary>資格を選ぶ</summary>
            <ul>
                <?php foreach ($certifications as $choice) : ?>
                    <li><?= $this->Html->link($choice['name'], $path . '?'
                        . http_build_query(['certification_code' => $choice['code']])) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    </section>
    <p><?= $this->Html->link($listing ? '復習メニュー' : 'ブックマーク一覧',
        ($listing ? '/review' : '/review/bookmarks') . $query) ?></p>
    <?php if (!$listing) : ?>
        <?php
        $reviews = [
            'incorrect' => ['REVIEW_INCORRECT', '最新の有効な回答が不正解だった問題を復習します。'],
            'unanswered' => ['REVIEW_UNANSWERED', '有効な確定回答がない問題を演習します。'],
            'bookmarked' => ['REVIEW_BOOKMARK', '登録したブックマークから出題可能な問題を復習します。'],
        ];
        ?>
        <?php if (!$exam) : ?>
            <p><?= $standardReview ? '演習は準備中です。' : '復習する資格を選んでください。' ?></p>
        <?php endif; ?>
        <div class="dashboard-review-grid">
            <?php foreach ($reviews as $key => [$mode, $description]) : ?>
                <?php $label = \App\Service\Practice\Practice::REVIEW_MODES[$mode]; ?>
                <section class="dashboard-panel dashboard-review">
                    <h2 class="h4"><?= h($label) ?></h2>
                    <p><?= h($description) ?></p>
                    <?php if ($summary !== null) : ?>
                        <p>出題可能 <?= h($summary[$key]) ?>問</p>
                        <?php if ($summary[$key] > 0) : ?>
                            <p><?= $this->Html->link($label . 'の設定へ', '/practice/setup?' . http_build_query(
                                $setupSelection + ['mode' => $mode],
                            ), ['class' => 'btn btn-primary']) ?></p>
                        <?php else : ?>
                            <p class="small">この試験版には、条件に合う問題がありません。</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php else : ?>
        <section class="dashboard-panel">
            <h2 class="h4">ブックマーク復習</h2>
            <?php if ($exam) : ?>
                <p>出題可能 <?= h($bookmarks['available']) ?>問</p>
                <?php if ($bookmarks['available'] > 0) : ?>
                    <p><?= $this->Html->link('ブックマーク復習の設定へ', '/practice/setup?' . http_build_query(
                        $setupSelection + ['mode' => \App\Service\Practice\Practice::BOOKMARK_REVIEW],
                    ), ['class' => 'btn btn-primary']) ?></p>
                <?php else : ?>
                    <p>この試験版に出題可能なブックマークはありません。</p>
                <?php endif; ?>
            <?php else : ?>
                <p><?= $standardReview ? '演習は準備中です。' : '復習する資格を選んでください。' ?></p>
            <?php endif; ?>
        </section>
        <p>登録総数 <?= h($bookmarks['total']) ?>件</p>
        <ul class="list-unstyled mb-3">
            <?php foreach ($bookmarks['items'] as $item) : ?>
                <li class="list-group-item dashboard-panel">
                    <p class="fw-bold mb-1"><?= h($item['code']) ?> ／ <?= h($item['certification']) ?></p>
                    <p class="small text-body-secondary mb-1">登録日時 <?= h((new DateTimeImmutable('@' . $item['marked']))
                        ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s')) ?> JST</p>
                    <?php if ($item['prompt'] !== null) : ?>
                        <p><?= h($item['prompt']) ?> <span class="text-muted">公開中・演習可能</span></p>
                    <?php elseif ($item['status'] !== 'PUBLISHED' || $item['certification_status'] !== 'PUBLISHED') : ?>
                        <p>公開停止・利用不可</p>
                    <?php elseif ($exam) : ?>
                        <p><?= $item['included'] ? 'この試験版では利用不可' : '選択中の試験版に未収録' ?></p>
                    <?php endif; ?>
                    <?= $this->element('ui/practice_post', [
                        'url' => '/learning-bookmarks/' . rawurlencode($item['code']),
                        'operationKind' => 'remove', 'operationTarget' => $item['code'],
                        'label' => 'ブックマーク解除', 'variant' => 'secondary',
                        'fields' => $selection + ['actor' => $actor,
                            'return_to' => 'bookmarks', 'enabled' => 0, 'page' => $bookmarks['page']],
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($bookmarks['pages'] > 1) : ?>
            <nav aria-label="ブックマーク一覧のページ">
                <?php if ($bookmarks['page'] > 1) : ?>
                    <?= $this->Html->link('前へ', $path . '?' . http_build_query(
                        $selection + ['page' => $bookmarks['page'] - 1],
                    )) ?>
                <?php endif; ?>
                <span><?= h($bookmarks['page']) ?> / <?= h($bookmarks['pages']) ?></span>
                <?php if ($bookmarks['page'] < $bookmarks['pages']) : ?>
                    <?= $this->Html->link('次へ', $path . '?' . http_build_query(
                        $selection + ['page' => $bookmarks['page'] + 1],
                    )) ?>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
