<?php
use App\Service\Admin\AutProduction;
use App\Service\Drive\Aut017Jobs;
?>
<h2 class="h5">随時作問</h2>
<?php if (!$owner) : ?>
    <p>随時作問はOWNERが実行できます。<?= $this->Html->link('実行履歴を見る', $path . '?tab=history') ?></p>
<?php elseif (!isset($intent)) : ?>
    <p><?= h($date) ?>（JST）の依頼を発行します。残り<?= h($remaining) ?>問（上限<?= h($limit) ?>問）。</p>
    <?php $eligible = array_filter($editions, static fn(array $row): bool => AutProduction::reservable($system, $row)); ?>
    <?php if ($eligible === []) : ?>
        <p class="alert alert-warning">
            現在発行できる試験版がありません。<?= $this->Html->link('作問設定を確認', $path . '?tab=settings') ?>
        </p>
    <?php else : ?>
        <form method="get" action="<?= h($path) ?>" class="border rounded p-3 mb-3">
            <input type="hidden" name="tab" value="adhoc">
            <div class="row g-3 align-items-end">
                <div class="col-12 col-lg-7">
                    <label for="aut-adhoc-profile" class="form-label">資格・試験版</label>
                    <select class="form-select" name="profile" id="aut-adhoc-profile" required>
                        <option value="">資格・試験版を選択</option>
                        <?php foreach ($eligible as $edition) : ?>
                            <option value="<?= h($edition['profile_id']) ?>">
                                <?= h($edition['cert_name']) ?> ／ <?= h($edition['exam_name']) ?>
                                （<?= h($edition['exam_code']) ?>）
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-sm-auto">
                    <label for="aut-adhoc-count" class="form-label">作問数</label>
                    <input type="number" id="aut-adhoc-count" name="count" class="form-control"
                           min="1" max="<?= h($limit) ?>" value="1" required>
                </div>
                <div class="col-12 col-sm-auto">
                    <button class="btn btn-primary" type="submit">発行内容を確認</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
    <p>失敗・部分完了した依頼から再作問する場合は<?= $this->Html->link('実行履歴', $path . '?tab=history') ?>で元の依頼を開いてください。</p>
<?php else : ?>
    <?php
    $conditions = $job === null ? [] : Aut017Jobs::conditions($job);
    $state = $job['status'] ?? null;
    $confirmed = isset($conditions['confirmed_at']) && !in_array($state, ['ISSUING', 'RESERVED', 'CANCELLED'], true);
    $reason = $conditions['preparation_error'] ?? $issueError ?? $conditions['delivery_error'] ?? null;
    $canPublish = $intent['date'] === $date && in_array($state, [null, 'RESERVED', 'ISSUING'], true);
    $action = match (true) {
        $state === 'ISSUING' || $intent['operation'] === 'recover' => 'Drive配布を再照合',
        $intent['operation'] === 'retry' => '不足分を発行',
        default => '追加依頼を発行',
    };
    $target = ($job['cert_name'] ?? $edition['cert_name'] ?? '') . ' ／ '
        . ($job['exam_name'] ?? $edition['exam_name'] ?? '');
    ?>
    <section class="border rounded p-3 mb-3 text-break" aria-labelledby="aut-adhoc-heading">
        <h3 class="h6" id="aut-adhoc-heading"><?= h($canPublish ? $action : '発行結果') ?></h3>
        <dl class="row mb-2">
            <dt class="col-sm-4">資格・試験版</dt><dd class="col-sm-8"><?= h($target) ?></dd>
            <dt class="col-sm-4">制作日（JST）</dt><dd class="col-sm-8"><?= h($intent['date']) ?></dd>
            <dt class="col-sm-4">作問数</dt><dd class="col-sm-8"><?= h($intent['count']) ?>問</dd>
            <?php if ($intent['sourceId'] !== null) : ?>
                <dt class="col-sm-4">再作問元</dt>
                <dd class="col-sm-8"><?= $this->Html->link('依頼 #' . $intent['sourceId'],
                    $path . '?tab=history&job=' . $intent['sourceId']) ?></dd>
            <?php endif; ?>
            <dt class="col-sm-4">依頼UUID</dt><dd class="col-sm-8"><?= h($intent['request']) ?></dd>
        </dl>
        <?php if ($confirmed) : ?>
            <p class="alert alert-success" role="status">Driveへの配布を確認しました。</p>
            <p>AI作問の開始記録と登録結果は実行履歴で確認できます。</p>
        <?php elseif ($reason !== null) : ?>
            <p class="alert alert-warning" role="status">
                <?= h($issueMessage($reason) ?? '発行処理を完了できませんでした。運用ログを確認してください。') ?>
                （<?= h($reason) ?>）
            </p>
        <?php elseif ($state === 'ISSUING') : ?>
            <p class="alert alert-warning" role="status">Drive配布の確認待ちです。同じUUIDで再照合できます。</p>
        <?php elseif ($state === 'CANCELLED') : ?>
            <p class="alert alert-secondary" role="status">この依頼は取り消されています。</p>
        <?php endif; ?>
        <?php if ($intent['date'] !== $date) : ?>
            <p>制作日が変わりました。実行履歴で依頼の状態を確認してください。</p>
        <?php endif; ?>
        <?php if ($canPublish) : ?>
            <?= $this->Form->create(null, ['url' => $url(['intent' => $encoded]), 'id' => 'aut-adhoc-issue', 'class' => 'mb-3']) ?>
            <?= $this->Form->hidden('intent', ['value' => $encoded]) ?>
            <?= $this->element('admin_reauth_button', [
                'label' => $action, 'target' => $target . '（' . $intent['count'] . '問）',
                'options' => ['class' => 'btn btn-primary'],
            ]) ?>
            <?= $this->Form->end() ?>
            <p class="small text-body-secondary">応答が途切れた場合はこの画面を再読込し、同じ依頼の状態を確認してください。</p>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-3">
            <?php if ($job !== null) : ?>
                <?= $this->Html->link('この依頼の実行履歴', $path . '?tab=history&job=' . $job['id']) ?>
            <?php endif; ?>
            <?= $this->Html->link('随時作問の入力に戻る', $url()) ?>
        </div>
    </section>
<?php endif; ?>
