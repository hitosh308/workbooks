<?php
$this->assign('title', '詳細学習状況');
$examPath = rawurlencode($certification) . '/' . rawurlencode($version);
$selection = http_build_query(['certification_code' => $certification, 'exam_version_code' => $version]);
$progress = $metrics['progress'];
$percent = static fn(int $correct, int $total): string => $total === 0
    ? '未測定' : round(100 * $correct / $total, 1) . '%';
$accuracy = [
    ['累計正答率', $metrics['correct'], $metrics['answers'], 'すべての有効回答のうち、正解した割合です。'],
    ['初回正答率', $metrics['first_correct'], $progress['completed'], '各問題の最初の有効回答が正解だった割合です。'],
    ['再回答正答率', $metrics['retry_correct'], $metrics['retries'], '各問題の2回目以降の有効回答が正解だった割合です。'],
    ['最新正答率', $metrics['latest_correct'], $progress['completed'], '各問題の最新有効回答が正解だった割合です。'],
];
?>
<div class="learning-dashboard">
    <?= $this->element('ui/heading', ['title' => '詳細学習状況', 'level' => 1]) ?>
    <p class="text-break"><?= h($exam['certification']) ?> ／ <?= h($exam['name']) ?></p>
    <p class="d-flex flex-wrap gap-3">
        <?= $this->Html->link('マイページ', '/mypage') ?>
        <?= $this->Html->link('この試験版の学習履歴', '/mypage/history?' . http_build_query([
            'certification' => $certification, 'version' => $version,
        ])) ?>
    </p>

    <section class="dashboard-panel">
        <h2 class="h4">学習指標</h2>
        <div class="my-learning-stat-progress">
            <?= $this->element('practice/learning_progress', $progress) ?>
            <p class="small text-body-secondary mb-0">演習可能な問題のうち、有効回答がある問題の割合です。</p>
        </div>
        <dl class="dashboard-facts">
            <dt>演習可能問題数</dt><dd><?= h($progress['total']) ?> 問</dd>
            <dt>回答済み問題数</dt><dd><?= h($progress['completed']) ?> 問</dd>
            <dt>累計回答数</dt><dd><?= h($metrics['answers']) ?> 件
                <span class="d-block small">同じ問題への再回答も含めた、有効回答の件数です。</span></dd>
        </dl>
        <div class="row g-3">
            <?php foreach ($accuracy as [$label, $numerator, $denominator, $description]) : ?>
                <div class="col-12 col-sm-6">
                    <dl class="card p-3 h-100 mb-0">
                        <dt><?= h($label) ?></dt>
                        <dd class="dashboard-rate"><?= h($percent($numerator, $denominator)) ?>
                            <?php if ($denominator > 0) : ?>
                                <span class="small">（<?= h($numerator) ?> / <?= h($denominator) ?>）</span>
                            <?php endif; ?>
                        </dd>
                        <dd class="small mb-0"><?= h($description) ?></dd>
                    </dl>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="dashboard-panel">
        <h2 class="h4">復習・追加演習</h2>
        <ul>
            <li>不正解復習 <strong><?= h($review['incorrect']) ?> 問</strong></li>
            <li>未回答復習 <strong><?= h($review['unanswered']) ?> 問</strong></li>
            <li>ブックマーク復習 <strong><?= h($review['bookmarked']) ?> 問</strong></li>
        </ul>
        <div class="d-flex flex-wrap gap-2">
            <?= $this->Html->link('復習メニュー', '/review?' . $selection, ['class' => 'btn btn-primary']) ?>
            <?= $this->Html->link('試験版詳細', '/certifications/' . $examPath, ['class' => 'btn btn-outline-primary']) ?>
            <?php if ($progress['total'] > 0) : ?>
                <?= $this->Html->link('演習設定', '/practice/setup?' . http_build_query(['certification_code' => $certification]), ['class' => 'btn btn-outline-primary']) ?>
            <?php endif; ?>
        </div>
    </section>

    <section class="dashboard-panel">
        <h2 class="h4">分野別学習状況</h2>
        <?php if (!$domains) : ?>
            <p>公開中の分野はありません。</p>
        <?php else : ?>
            <p>親分野には子孫分野の問題も含みます。複数分野への所属や分野未所属の問題があるため、
                分野別件数の合計は試験版全体の件数と異なる場合があります。</p>
            <div class="row g-3">
                <?php foreach ($domains as $domain) :
                    $domainProgress = $domain['progress'];
                    $answered = $domainProgress['completed'];
                    $available = $domainProgress['total'];
                    $correct = $domain['latest_correct'];
                    ?>
                    <div class="col-12 col-md-6">
                        <section class="card p-3 h-100">
                            <h3 class="h5 text-break"><?= h($domain['name']) ?></h3>
                            <div class="my-learning-domain-rate">
                                <div class="d-flex flex-wrap justify-content-between gap-1 small mb-1">
                                    <span>最新正答率</span>
                                    <strong><?= h($percent($correct, $answered)) ?></strong>
                                </div>
                                <?php if ($answered > 0) : ?>
                                    <progress class="ui-progress" max="100" value="<?= h(round(100 * $correct / $answered, 1)) ?>"
                                        aria-label="<?= h($domain['name']) ?>の最新正答率"><?= h($percent($correct, $answered)) ?></progress>
                                <?php else : ?>
                                    <span class="ui-progress my-learning-unmeasured" aria-hidden="true"></span>
                                <?php endif; ?>
                            </div>
                            <?= $this->element('practice/learning_progress', $domainProgress) ?>
                            <dl class="dashboard-facts mt-3 mb-0">
                                <dt>演習可能問題数</dt><dd><?= h($available) ?> 問</dd>
                                <dt>回答済み問題数</dt><dd><?= h($answered) ?> 問</dd>
                                <dt>未回答問題数</dt><dd><?= h($available - $answered) ?> 問</dd>
                                <dt>最新不正解問題数</dt><dd><?= h($answered - $correct) ?> 問</dd>
                            </dl>
                        </section>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>
