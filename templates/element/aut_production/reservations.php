<?php
use App\Service\Admin\AutProduction;

$this->Html->script('aut-reservation-input', ['block' => true, 'defer' => true]);
$min = $tomorrow->format('Y-m-d');
$limit = (int)$system['daily_question_limit'];
$enabled = (bool)$system['enabled'];
$retryId = $retry['id'] ?? null;
$eligible = [];
foreach ($editions as $edition) {
    if (AutProduction::reservable($system, $edition)) {
        $eligible[$edition['profile_id']] = $edition;
    }
}
$selected = is_scalar($selected) ? (string)$selected : '';
$count = is_scalar($count) ? (string)$count : '';
$from = is_string($from) ? $from : '';
$to = is_string($to) ? $to : '';
$filter = ['from' => $from, 'to' => $to, 'profile' => $selected, 'count' => $count, 'retry' => $retryId];
?>
<h2 class="h5"><?= $retryId === null ? '作問を予約する' : '失敗・一部完了した依頼を再予約する' ?></h2>
<p>通常予約は全資格・試験版でJST制作日ごとに1件までです。日次問題数上限は<?= h($limit) ?>問です。</p>
<?php if (!$enabled) : ?>
    <p class="alert alert-warning">システム全体の自動作問が停止中です。</p>
<?php endif; ?>
<?php if ($retry !== null) : ?>
    <p class="text-break">
        元の依頼 #<?= h($retryId) ?>（<?= h($retry['scheduled_on']) ?>）
        <?= h($retry['cert_name']) ?> ／ <?= h($retry['exam_name']) ?>
        <a href="<?= h($path) ?>?tab=history&amp;job=<?= h($retryId) ?>">元の実行結果を見る</a>
    </p>
<?php endif; ?>
<form method="get" action="<?= h($path) ?>" class="row g-2 align-items-end mb-3"
      data-max-reservation-days="<?= h(AutProduction::MAX_RESERVATION_DAYS) ?>">
    <input type="hidden" name="tab" value="reservations">
    <?php if ($retryId !== null) : ?>
        <input type="hidden" name="retry" value="<?= h($retryId) ?>">
    <?php elseif ($owner && $eligible !== []) : ?>
        <div class="col-12">
            <label for="aut-edition" class="form-label">資格・試験版</label>
            <select class="form-select" name="profile" id="aut-edition">
                <option value="">資格・試験版を選択</option>
                <?php foreach ($eligible as $id => $edition) : ?>
                    <option value="<?= h($id) ?>" <?= $selected === (string)$id ? 'selected' : '' ?>>
                        <?= h($edition['cert_name']) ?> ／ <?= h($edition['exam_name']) ?>
                        （<?= h($edition['exam_code']) ?>）
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <div class="col-12 col-sm-6 col-xl-auto">
        <label for="aut-from" class="form-label">制作日・開始日（JST）</label>
        <input type="date" class="form-control" id="aut-from" name="from" min="<?= h($min) ?>"
               max="9999-12-31" value="<?= h($from) ?>" required>
    </div>
    <div class="col-12 col-sm-6 col-xl-auto">
        <label for="aut-to" class="form-label">終了日（期間予約のみ）</label>
        <input type="date" class="form-control" id="aut-to" name="to" min="<?= h($min) ?>"
               max="9999-12-31" value="<?= h($to !== $from ? $to : '') ?>" aria-describedby="aut-range-help">
    </div>
    <?php if ($owner && $eligible !== []) : ?>
        <div class="col-12 col-sm-6 col-xl-auto">
            <label for="aut-count" class="form-label">1日当たりの問題数</label>
            <input type="number" class="form-control" id="aut-count" name="count" min="1"
                   max="<?= h($limit) ?>" value="<?= h($count) ?>" required>
        </div>
    <?php endif; ?>
    <div class="col-auto"><button class="btn btn-outline-primary" type="submit">日別の予約枠を確認</button></div>
    <div class="col-12 form-text" id="aut-range-help">
        開始日・終了日を含めて最大<?= h(AutProduction::MAX_RESERVATION_DAYS) ?>日間
    </div>
</form>
<?php if ($rangeError !== null && !isset($message)) : ?>
    <p class="alert alert-danger" role="alert"><?= h($rangeError->getMessage()) ?></p>
<?php endif; ?>
<?php if ($countError !== null && !isset($message)) : ?>
    <p class="alert alert-danger" role="alert"><?= h($countError->getMessage()) ?></p>
<?php endif; ?>
<?php if ($rangeError === null) : ?>
<h3 class="h6">日別の予約枠</h3>
<div class="table-responsive">
    <table class="table table-sm align-middle">
        <thead><tr><th scope="col">制作日</th><th scope="col">予約・発行済み</th><th scope="col">通常予約の状況</th></tr></thead>
        <tbody>
        <?php foreach ($dates as $date) :
            $occupied = (int)($usage[$date]['occupied'] ?? 0);
            $remaining = max(0, $limit - $occupied);
            ?>
            <tr>
                <th scope="row"><?= h($date) ?></th>
                <td><?= h($occupied) ?>問</td>
                <td><?= in_array($date, $booked, true) ? '予約済み'
                    : ($remaining > 0 ? '予約可能（最大' . h($remaining) . '問）' : '日次問題数上限に到達') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($capacityPage > 1 || $moreDays) : ?>
    <nav class="d-flex flex-wrap gap-3 mb-3" aria-label="日別の予約枠のページ">
        <?php if ($capacityPage > 1) : ?>
            <?= $this->Html->link('前の日付', $url($filter + ['capacity_page' => $capacityPage - 1])) ?>
        <?php endif; ?>
        <?php if ($moreDays) : ?>
            <?= $this->Html->link('次の日付', $url($filter + ['capacity_page' => $capacityPage + 1])) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
<?php endif; ?>
<?php if ($booked !== []) : ?>
    <p class="alert alert-warning"><?= h(implode('、', $booked)) ?>はすでに通常予約があります。
        別の日を選択するか、既存の予約を変更してください。</p>
<?php endif; ?>
<?php if ($owner && isset($eligible[$selected]) && $rangeError === null && $countError === null && $booked === []) : ?>
    <?php $edition = $eligible[$selected] ?>
    <?= $this->Form->create(null, ['url' => $path . '/' . ($retryId === null ? 'reserve' : 'retry'),
        'id' => 'aut-reserve', 'class' => 'border rounded p-3 mb-4 text-break']) ?>
    <?= $this->Form->hidden('reservation', ['value' => $uuid]) ?>
    <?= $this->Form->hidden('from', ['value' => $from]) ?>
    <?= $this->Form->hidden('to', ['value' => $to]) ?>
    <?= $this->Form->hidden('count', ['value' => $count]) ?>
    <?= $retryId === null ? $this->Form->hidden('profile', ['value' => $selected])
        : $this->Form->hidden('job', ['value' => $retryId]) ?>
    <p><?= h($edition['cert_name']) ?> ／ <?= h($edition['exam_name']) ?><br>
        <?= h($from) ?><?= $to !== $from && $to !== '' ? ' 〜 ' . h($to) : '' ?>（1依頼<?= h($count) ?>問）</p>
    <button class="btn btn-primary" type="submit"><?= $retryId === null ? '予約を確定' : '再予約を確定' ?></button>
    <?= $this->Form->end() ?>
<?php elseif ($owner && ($eligible === [] || ($retryId !== null && !isset($eligible[$selected])))) : ?>
    <p>予約できる試験版を <a href="<?= h($path) ?>?tab=settings">作問設定</a> で確認してください。</p>
<?php endif; ?>

<h2 class="h5 mt-4">予約一覧</h2>
<?php if ($groups === []) : ?>
    <p>表示する予約がありません。</p>
<?php endif; ?>
<?php foreach (array_slice($groups, 0, AutProduction::PAGE_SIZE, true) as $rows) : ?>
    <?php $first = $rows[0]; $last = $rows[count($rows) - 1]; ?>
    <details class="border rounded mb-2 p-3 text-break">
        <summary>
            <?= h($first['scheduled_on']) ?><?= count($rows) > 1 ? ' 〜 ' . h($last['scheduled_on']) : '' ?>
            <?= h($first['cert_name']) ?> ／ <?= h($first['exam_name']) ?>（<?= count($rows) ?>日別依頼）
        </summary>
        <ul class="list-group list-group-flush mt-2">
        <?php foreach ($rows as $row) : ?>
            <li class="list-group-item px-0">
                <strong><?= h($row['scheduled_on']) ?></strong>
                <?= h($row['question_count']) ?>問（<?= h($label($row['status'])) ?>、依頼 #<?= h($row['id']) ?>）
                <?php $reason = $issuanceError($row['issued_conditions']); ?>
                <?php if ($reason !== null) : ?>
                    <div class="text-body-secondary"><?= h($reason) ?></div>
                <?php endif; ?>
                <?php if ((bool)$row['issued']) : ?>
                    <?= $this->Html->link('実行履歴', $path . '?tab=history&job=' . $row['id']) ?>
                <?php elseif ($owner && $row['status'] === 'RESERVED') : ?>
                    <?= $this->element('aut_production/change_reservation', compact('row', 'min', 'limit')) ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </details>
<?php endforeach; ?>
<?= $this->element('aut_production/pagination', [
    'url' => $url, 'more' => count($groups) > AutProduction::PAGE_SIZE, 'query' => $filter + ['capacity_page' => $capacityPage],
]) ?>
