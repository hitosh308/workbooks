<?php
$lead = ($schedule[0]['rank'] ?? 4) < 4 ? $schedule[0] : null;
$others = $lead === null ? $schedule : array_slice($schedule, 1);
if ($schedule) {
    $this->Html->script('exam-schedule', ['block' => true, 'defer' => true]);
}
?>
<section class="card p-3 p-md-4" aria-labelledby="catalog-schedule" data-exam-schedule
    <?php if ($schedule) : ?>data-schedule-as-of="<?= h(json_encode($scheduleAsOf, JSON_THROW_ON_ERROR)) ?>"<?php endif; ?>>
    <h2 class="h4 mb-3" id="catalog-schedule">次回試験日程</h2>
    <p class="text-body-secondary mb-0" data-schedule-empty <?= $lead !== null ? 'hidden' : '' ?>>
        日程未確認<?php if ($selected === null) : ?>（対象の公開版なし）<?php endif; ?>
    </p>
    <div data-schedule-lead>
        <?php if ($lead !== null) : ?>
            <?= $this->element('catalog/occurrence', ['round' => $lead]) ?>
        <?php endif; ?>
    </div>
    <?php if ($schedule) : ?>
        <details class="mt-3" data-schedule-more <?= !$others ? 'hidden' : '' ?>>
            <summary>ほかの公表日程</summary>
            <div class="catalog-occurrences d-grid gap-3 mt-2">
                <?php foreach ($others as $round) : ?>
                    <?= $this->element('catalog/occurrence', compact('round')) ?>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
</section>
