<?php
use App\Service\Practice\Practice;

$cert = ['certification_code' => $card['certification_code']];
$version = $cert + ['exam_version_code' => $card['exam_code']];
$reviewSelection = $card['standard'] ? $version + ['standard_review' => '1'] : $version;
$examPath = rawurlencode($card['certification_code']) . '/' . rawurlencode($card['exam_code']);
$date = $localDate($card['last_studied_at']);
$progress = $card['progress'];
$rate = $progress['total'] ? (int)round(100 * $card['rate']) : null;
$latestCorrect = $progress['completed'] - $card['review']['incorrect'];
$accuracy = $progress['completed'] ? round(100 * $latestCorrect / $progress['completed'], 1) . '%' : '未測定';
$canStart = $card['standard'] && $progress['total'] > 0;
$reviews = [
    'incorrect' => ['不正解問題', Practice::INCORRECT_REVIEW],
    'unanswered' => ['未回答問題', Practice::UNANSWERED_REVIEW],
    'bookmarked' => ['出題可能なブックマーク', Practice::BOOKMARK_REVIEW],
];
?>
<details class="my-learning-card" <?= $expanded ? 'open' : '' ?>>
    <summary>
        <span>
            <strong class="my-learning-cert-name"><?= h($card['certification']) ?></strong>
            <span class="my-learning-date small text-body-secondary">最終学習日
                <time datetime="<?= h($date->format(DATE_ATOM)) ?>"><?= h($date->format('Y/m/d')) ?></time>
            </span>
        </span>
        <span class="my-learning-card-progress">
            <span class="my-learning-card-count small">
                <span>回答済み <?= h($progress['completed']) ?> / <?= h($progress['total']) ?>問</span>
                <span>進捗 <strong><?= h($rate === null ? '未測定' : $rate . '%') ?></strong></span>
            </span>
            <?php if ($rate !== null) : ?>
                <progress class="ui-progress" max="100" value="<?= h($rate) ?>" aria-label="学習進捗率"><?= h($rate) ?>%</progress>
            <?php else : ?>
                <span class="ui-progress" aria-hidden="true"></span>
            <?php endif; ?>
        </span>
    </summary>
    <div class="my-learning-card-body">
        <p class="small text-body-secondary mb-2">対象試験版 <?= h($card['exam']) ?></p>
        <dl class="my-learning-card-metrics">
            <div><dt>最新正答率</dt><dd><?= h($accuracy) ?></dd></div>
            <?php foreach ($reviews as $key => [$label, $mode]) :
                $count = $card['review'][$key];
                ?>
                <div>
                    <dt><?= h($label) ?></dt>
                    <dd><?= h($count) ?> <span>問</span></dd>
                    <?php if ($count > 0 && $mode !== Practice::UNANSWERED_REVIEW) : ?>
                        <?= $this->Html->link(
                            Practice::REVIEW_MODES[$mode] . 'の設定へ',
                            '/practice/setup?' . http_build_query($reviewSelection + ['mode' => $mode]),
                            ['class' => 'small'],
                        ) ?>
                    <?php elseif ($count === 0) : ?>
                        <span class="small text-body-secondary">出題対象なし</span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </dl>
        <div class="my-learning-buttons">
            <?php if ($canStart) : ?>
                <?= $this->Html->link('問題演習を始める', '/practice/setup?' . http_build_query($cert), [
                    'class' => 'btn btn-primary',
                ]) ?>
            <?php else : ?>
                <button type="button" class="btn btn-primary" disabled>問題演習を始める</button>
            <?php endif; ?>
            <?php if ($canStart && $card['test_enabled']) : ?>
                <?= $this->Html->link('実力テスト', '/mock-test/setup?' . http_build_query($cert), [
                    'class' => 'btn btn-outline-primary',
                ]) ?>
            <?php else : ?>
                <button type="button" class="btn btn-outline-primary" disabled>実力テスト</button>
            <?php endif; ?>
            <?php if (!$guest) : ?>
                <?= $this->Html->link('詳細学習状況', '/mypage/statistics/' . $examPath, [
                    'class' => 'btn btn-outline-primary',
                ]) ?>
            <?php endif; ?>
        </div>
        <?php if (!$canStart || !$card['test_enabled']) : ?>
            <p class="small text-body-secondary mt-2 mb-0">
                <?= !$canStart ? '新規演習は準備中です。' : 'この試験版では実力テストを利用できません。' ?>
            </p>
        <?php endif; ?>
        <div class="my-learning-links mt-2">
            <?= $this->Html->link('資格詳細', '/certifications/' . rawurlencode($card['certification_code'])) ?>
            <?= $this->Html->link('この資格の復習メニュー', '/review?' . http_build_query($cert)) ?>
        </div>
        <?php if ($card['other_versions']) : ?>
            <details class="my-learning-other">
                <summary><?= $card['standard'] ? 'ほかの学習済み試験版' : '学習済み試験版' ?>（<?= h(count($card['other_versions'])) ?>件）</summary>
                <ul class="dashboard-list mb-0 mt-1">
                    <?php foreach ($card['other_versions'] as $other) :
                        $otherPath = rawurlencode($card['certification_code']) . '/' . rawurlencode($other['exam_code']);
                        ?>
                        <li>
                            <strong><?= h($other['exam']) ?></strong>
                            <div class="my-learning-links">
                                <?= $this->Html->link('試験版詳細', '/certifications/' . $otherPath) ?>
                                <?= $this->Html->link('復習メニュー', '/review?' . http_build_query(
                                    $cert + ['exam_version_code' => $other['exam_code']],
                                )) ?>
                                <?php if (!$guest) : ?>
                                    <?= $this->Html->link('詳細学習状況', '/mypage/statistics/' . $otherPath) ?>
                                    <?= $this->Html->link('学習履歴', '/mypage/history?' . http_build_query([
                                        'certification' => $card['certification_code'], 'version' => $other['exam_code'],
                                    ])) ?>
                                <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </div>
</details>
