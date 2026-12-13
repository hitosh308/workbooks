<?php
use App\Service\Admin\PresentationInput;

$level = $metrics['difficulty_level'] ?? null;
$rate = $metrics['pass_rate_pct'] ?? null;
$min = $metrics['study_hours_min'] ?? null;
$max = $metrics['study_hours_max'] ?? null;
$fee = $metrics['fee_jpy'] ?? null;
$values = [
    'difficulty' => ['難易度', $level === null ? null : "$level / 5"],
    'pass' => ['合格率', $rate === null ? null : rtrim(rtrim(number_format((float)$rate, 2, '.', ''), '0'), '.') . '%'],
    'study' => ['勉強時間', $min === null ? null : ($min === $max ? $min : "{$min}〜{$max}") . '時間'],
    'fee' => ['受験料', $fee === null ? null : number_format((int)$fee) . '円'],
];
?>
<dl class="catalog-metrics mb-0" aria-label="試験の主要指標">
    <?php foreach ($values as $key => [$label, $value]) : ?>
        <div class="card catalog-metric p-3 p-md-4">
            <dt class="small text-body-secondary"><?= h($label) ?></dt>
            <dd class="catalog-metric-value mb-0">
                <?php if ($key === 'difficulty' && $level !== null) : ?>
                    <span class="catalog-metric-stars" aria-hidden="true"><?= h(str_repeat('★', (int)$level) . str_repeat('☆', 5 - (int)$level)) ?></span>
                    <span class="visually-hidden"><?= h($value) ?></span>
                <?php else : ?>
                    <?= h($value ?? '未確認') ?>
                <?php endif; ?>
            </dd>
            <?php if ($value !== null) : ?>
                <dd class="small text-body-secondary mb-0">
                    <?php $basis = $metrics[$key . '_basis'] ?? 'OFFICIAL'; ?>
                    <?= h(PresentationInput::BASIS[$basis]) ?>
                    <?php if ($key === 'pass') : ?>
                        <span class="d-block"><?= h($metrics['pass_exam_year'] . '年度 ' . ($metrics['pass_exam_session'] ?? '年度集計')) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($metrics[$key . '_conditions'])) : ?>
                        <span class="d-block"><?= h($metrics[$key . '_conditions']) ?></span>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</dl>
