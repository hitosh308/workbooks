<?php $accuracy = $result['accuracy'] === null ? null : round($result['accuracy'], 1); ?>
<div class="card dashboard-summary">
    <dl class="dashboard-score">
        <div class="dashboard-score-value"<?= $accuracy === null ? '' : ' style="--score: ' . h($accuracy) . '%"' ?>>
            <dt>正答率</dt>
            <dd><?= $accuracy === null ? '未測定' : h($accuracy) . '%' ?></dd>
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
