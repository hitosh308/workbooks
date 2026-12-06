<?php $accuracy = $result['accuracy'] === null ? null : round($result['accuracy'], 1); ?>
<div class="card dashboard-summary">
    <dl class="dashboard-score">
        <div class="dashboard-score-value">
            <dt>正答率</dt>
            <dd>
                <?php if ($accuracy !== null) : ?>
                    <svg aria-hidden="true" viewBox="0 0 100 100" focusable="false">
                        <circle class="score-track" cx="50" cy="50" r="46"/>
                        <circle cx="50" cy="50" r="46" pathLength="100"
                                stroke-dasharray="<?= h(max(0, min(100, $accuracy))) ?> 100"/>
                    </svg>
                <?php endif; ?>
                <?= $accuracy === null ? '未測定' : h($accuracy) . '%' ?></dd>
        </div>
    </dl>
    <dl class="dashboard-counts">
        <?php foreach ($labels as $key => $label) : ?>
            <div>
                <dt><?= h($label) ?></dt>
                <dd><?= h($result[$key]) ?><small>問</small></dd>
            </div>
        <?php endforeach; ?>
    </dl>
</div>
