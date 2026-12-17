<?php
use App\Service\Practice\Practice;
?>
<?php if ($hasLearning) : ?>
    <section class="my-learning-section" aria-labelledby="learning-summary">
        <h2 class="h4" id="learning-summary">学習全体</h2>
        <dl class="my-learning-totals">
            <?php foreach ($totals as [$label, $count, $unit]) : ?>
                <div>
                    <dt><?= h($label) ?></dt>
                    <dd><strong><?= h(number_format($count)) ?></strong> <span><?= h($unit) ?></span></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <p class="small text-body-secondary mb-0">回答済み問題は、学習した公開試験版ごとの有効回答がある問題の合計です。
            同じ問題に複数の試験版で回答した場合は、版ごとに数えます。</p>
    </section>
<?php else : ?>
    <section class="dashboard-panel">
        <h2 class="h4">資格を探して学習を始める</h2>
        <p>表示できる学習記録はありません。</p>
        <?= $this->Html->link('資格を探す', '/certifications', ['class' => 'btn btn-primary']) ?>
    </section>
<?php endif; ?>

<?php if ($latest) : ?>
    <section class="my-learning-section" aria-labelledby="learning-resume">
        <h2 class="h4" id="learning-resume">演習を続ける</h2>
        <div class="dashboard-panel my-learning-resume">
            <div class="my-learning-resume-row">
                <div>
                    <h3 class="h5 mb-1"><?= h($latest['certification']) ?></h3>
                    <p class="small text-body-secondary mb-2">
                        <?= h(Practice::MODE_LABELS[$latest['mode']] ?? $latest['mode']) ?>
                        ／ <?= h($latest['exam']) ?>
                    </p>
                    <?= $this->element('ui/progress', [
                        'completed' => $latest['answered_count'],
                        'total' => $latest['question_count'] - $latest['excluded_count'],
                        'label' => '演習の回答状況',
                    ]) ?>
                </div>
                <?= $this->Html->link('続きから解く', $exerciseUrl($latest), ['class' => 'btn btn-primary']) ?>
            </div>
            <?php if ($resumable) : ?>
                <details class="my-learning-other">
                    <summary>ほかの再開できる演習（<?= h(count($resumable)) ?>件）</summary>
                    <ul class="dashboard-list mb-0 mt-1">
                        <?php foreach ($resumable as $row) : ?>
                            <li class="my-learning-resume-row">
                                <div>
                                    <strong><?= h($row['certification']) ?></strong>
                                    <div class="small text-body-secondary mb-1">
                                        <?= h(Practice::MODE_LABELS[$row['mode']] ?? $row['mode']) ?> ／ <?= h($row['exam']) ?>
                                    </div>
                                    <?= $this->element('ui/progress', [
                                        'completed' => $row['answered_count'],
                                        'total' => $row['question_count'] - $row['excluded_count'],
                                        'label' => '演習の回答状況',
                                    ]) ?>
                                </div>
                                <?= $this->Html->link('続きから解く', $exerciseUrl($row), ['class' => 'btn btn-outline-primary']) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($cards) : ?>
    <section class="my-learning-section" aria-labelledby="learning-qualifications">
        <div class="my-learning-heading">
            <h2 class="h4 mb-0" id="learning-qualifications" tabindex="-1">学習中の資格</h2>
            <?= $this->Form->create(null, [
                'type' => 'get', 'url' => '/mypage#learning-qualifications', 'class' => 'my-learning-sort',
            ]) ?>
            <?php if ($showAll) : ?>
                <?= $this->Form->hidden('all', ['value' => '1']) ?>
            <?php endif; ?>
            <?php if ($bookmarkPage > 1) : ?>
                <?= $this->Form->hidden('bookmark_page', ['value' => $bookmarkPage]) ?>
            <?php endif; ?>
            <?= $this->Ui->field('sort', '並び替え', 'select', [
                'value' => $sort, 'data-submit-on-change' => true,
                'options' => ['' => '最近の学習順', 'progress' => '学習進捗率順'],
            ]) ?>
            <?= $this->Form->button('並び替えを適用', ['class' => 'btn btn-outline-primary']) ?>
            <?= $this->Form->end() ?>
        </div>
        <div class="my-learning-cards<?= $showAll ? ' my-learning-cards-all' : '' ?>">
            <?php foreach ($showAll ? $cards : array_slice($cards, 0, 3) as $index => $card) : ?>
                <?= $this->element('practice/dashboard_certification', [
                    'card' => $card, 'expanded' => $index === 0, 'guest' => $guest, 'localDate' => $localDate,
                ]) ?>
            <?php endforeach; ?>
        </div>
        <?php if (count($cards) > 3) : ?>
            <p class="mt-3 mb-0"><?= $this->Html->link(
                $showAll ? '上位3資格を表示' : '全件表示（' . count($cards) . '資格）',
                $dashboardUrl(
                    array_filter(['sort' => $sort, 'all' => $showAll ? null : '1']),
                    $bookmarkPage,
                    'learning-qualifications',
                ),
                ['class' => 'btn btn-outline-primary'],
            ) ?></p>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($recent || (!$guest && $hasLearning)) : ?>
    <section class="my-learning-section" aria-labelledby="learning-history">
        <h2 class="h4" id="learning-history">最近の学習履歴</h2>
        <?php if ($recent) : ?>
            <ul class="dashboard-panel dashboard-list my-learning-history">
                <?php foreach ($recent as $row) :
                    $date = $localDate($row['ended_at'] ?? $row['started_at']);
                    $accuracy = $row['accuracy'] === null ? '未測定' : round($row['accuracy'], 1) . '%';
                    ?>
                    <li>
                        <div>
                            <time class="small text-body-secondary" datetime="<?= h($date->format(DATE_ATOM)) ?>">
                                <?= h($date->format('Y/m/d H:i')) ?>（JST）
                            </time>
                            <div><strong><?= h($row['certification']) ?></strong></div>
                            <div class="small text-body-secondary">
                                <?= h(Practice::MODE_LABELS[$row['mode']] ?? $row['mode']) ?> ／ <?= h($row['exam']) ?>
                                ／ <?= $row['status'] === 'TERMINATED' ? '途中終了' : '完了' ?>
                            </div>
                        </div>
                        <div class="small my-learning-history-score">
                            <span>回答 <?= h($row['answered_count']) ?> 件</span>
                            <span>正答率 <strong><?= h($accuracy) ?></strong></span>
                        </div>
                        <?= $this->Html->link('演習結果へ', $exerciseUrl($row) . '/result', ['class' => 'btn btn-outline-primary']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <p class="small text-body-secondary">完了または途中終了した演習がここに表示されます。</p>
        <?php endif; ?>
        <?php if (!$guest) : ?>
            <?= $this->Html->link('すべての学習履歴', '/mypage/history', ['class' => 'btn btn-outline-primary']) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
