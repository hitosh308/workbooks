<?php
use App\Service\Admin\AutProduction;

$id = (int)$row['id'];
$expected = AutProduction::reservationVersion($row);
?>
<details class="mt-2">
    <summary>変更・取消</summary>
    <?= $this->Form->create(null, ['url' => $path . '/change', 'class' => 'row g-2 align-items-end mt-1 mb-2']) ?>
    <?= $this->Form->hidden('job', ['value' => $id]) ?>
    <?= $this->Form->hidden('expected', ['value' => $expected]) ?>
    <div class="col-sm-auto">
        <label class="form-label" for="aut-date-<?= $id ?>">変更後の制作日</label>
        <input type="date" class="form-control" id="aut-date-<?= $id ?>" name="date" min="<?= h($min) ?>"
               value="<?= h(max($min, $row['scheduled_on'])) ?>" required>
    </div>
    <div class="col-sm-auto">
        <label class="form-label" for="aut-count-<?= $id ?>">変更後の問題数</label>
        <input type="number" class="form-control" id="aut-count-<?= $id ?>" name="count" min="1"
               max="<?= h($limit) ?>" value="<?= h($row['question_count']) ?>" required>
    </div>
    <div class="col-auto"><button class="btn btn-outline-primary" type="submit">変更する</button></div>
    <?= $this->Form->end() ?>
    <?= $this->Form->create(null, ['url' => $path . '/cancel']) ?>
    <?= $this->Form->hidden('job', ['value' => $id]) ?>
    <?= $this->Form->hidden('expected', ['value' => $expected]) ?>
    <button class="btn btn-outline-danger" type="submit">この日別予約を取り消す</button>
    <?= $this->Form->end() ?>
</details>
