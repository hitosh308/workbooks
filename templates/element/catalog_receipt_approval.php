<?php
use App\Service\Admin\PresentationDecisions;

$eligible = static fn(?array $review): bool => isset($review['plan']) && !$review['plan']['holds'];
$available = count(array_filter($reviews, $eligible));
$canApprove = $owner && $available > 0;
?>
<p class="text-break">受付ID <code><?= h($receipt['request_uuid']) ?></code> · 全<?= count($items) ?>件 / 承認可能 <?= $available ?>件</p>
<?php if ($result !== null) : ?>
    <p class="alert alert-success" role="status">
        <?= (int)$result['count'] ?>件を承認・公開しました。
        <?= $result['replayed'] ? '同じ操作の再送を受け付け、確定済みの結果を表示しています。' : '' ?>
    </p>
<?php endif; ?>
<?php if (!$owner) : ?><p>一括承認はOWNERが行います。</p><?php endif; ?>
<?php if ($canApprove) : ?>
    <?php $this->Html->script('catalog-receipt-approval', ['block' => true, 'defer' => true]); ?>
    <?= $this->Form->create(null, ['url' => $approvalPath, 'id' => 'catalog-receipt-approval', 'autocomplete' => 'off',
        'valueSources' => []]) ?>
    <?= $this->Form->hidden('decision_id', ['value' => $decisionId]) ?>
    <?= $this->Form->hidden('cert', ['value' => $certId]) ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <button class="btn btn-outline-primary" type="button" data-approval-all disabled>全件選択</button>
        <button class="btn btn-outline-secondary" type="button" data-approval-none disabled>全件解除</button>
        <button class="btn btn-outline-secondary" type="button" data-approval-expand disabled>選択した明細の差分を開く</button>
        <output class="fw-semibold" data-approval-count aria-live="polite">0件選択中</output>
        <a href="#receipt-approval-submit" data-approval-jump hidden>承認操作へ</a>
    </div>
<?php endif; ?>
<?php if (!$items) : ?><p>この受付に表示情報の明細はありません。</p><?php endif; ?>
<?php foreach ($items as $item) : ?>
    <?php
    $id = (int)$item['id'];
    $review = $reviews[$id] ?? null;
    $plan = $review['plan'] ?? null;
    $selectable = $owner && $eligible($review);
    $pending = $item['status'] === 'DRAFT';
    $label = $kindLabels[$item['kind']] . ' #' . $id;
    $name = $item['title'] ?? ($item['exam_name'] ?? $cert['name']);
    $edition = $item['exam_name'] ?? (isset($review['item']['payload']['exam_version_id'])
        && (int)$review['item']['payload']['exam_version_id'] > 0
        ? '試験版 ID ' . (int)$review['item']['payload']['exam_version_id'] : '資格共通');
    ?>
    <article class="card p-3 mb-2 text-break" data-approval-item="<?= $id ?>">
        <h3 class="h6 mt-0 mb-2"><?= h($label . ' · ' . $name) ?></h3>
        <p class="mb-1"><?= h($edition) ?> · <?= h(PresentationDecisions::STATES[$item['status']]) ?> · 改訂 <?= (int)$item['revision'] ?>
            <?php if ($review !== null && !$eligible($review)) : ?>
                <span class="badge text-bg-warning"><?= $plan !== null ? '公開保留' : '要再確認' ?></span>
            <?php endif; ?>
        </p>
        <?php if ($owner) : ?>
            <label class="d-block mb-2">
                <input class="form-check-input me-1" type="checkbox" name="selected[]" value="<?= $id ?>"
                    <?= $selectable ? 'data-approval-select disabled' : 'disabled' ?>
                    aria-label="<?= h($label . ' を選択') ?>"> 承認対象に選択
            </label>
        <?php endif; ?>
        <?php if ($selectable) : ?>
            <input type="hidden" name="items[<?= $id ?>][revision]" value="<?= (int)$item['revision'] ?>">
            <input type="hidden" name="items[<?= $id ?>][plan_hash]" value="<?= h($plan['planHash']) ?>">
        <?php endif; ?>
        <?php if ($review !== null && $review['conflict'] !== null) : ?>
            <p class="text-danger mb-2"><?= h($review['conflict']) ?></p>
        <?php endif; ?>
        <?php if ($plan !== null) : ?>
            <details class="admin-action" data-approval-details>
                <summary>変更差分・影響範囲<?= $plan['holds'] ? '・公開保留理由' : '' ?></summary>
                <div class="px-3 py-2">
                    <?php if ($plan['classification'] === 'UNCHANGED') : ?><p>変更なし</p><?php endif; ?>
                    <?= $this->element('catalog_plan', compact('plan')) ?>
                    <?php if ($selectable && $plan['requiresRepublish']) : ?>
                        <label class="d-block mb-2"><input class="form-check-input me-1" data-approval-confirmation
                            type="checkbox" name="items[<?= $id ?>][republish]" value="1" required disabled>
                            この明細の停止済み情報を再公開する<?= $this->Ui->requiredBadge() ?></label>
                    <?php endif; ?>
                    <?php if ($selectable && ($plan['data']['material_type'] ?? null) === 'YOUTUBE') : ?>
                        <label class="d-block mb-2"><input class="form-check-input me-1" data-approval-confirmation
                            type="checkbox" name="items[<?= $id ?>][video_confirmed]" value="1" required disabled>
                            この明細のYouTube動画が現在公開されていることを確認した<?= $this->Ui->requiredBadge() ?></label>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>
        <div class="d-flex gap-3 flex-wrap">
            <a href="/admin/catalog/drafts/<?= $id ?>"><?= $pending ? '個別確認・承認' : '個別の決定履歴' ?></a>
            <?php if ($pending) : ?>
                <a href="/admin/catalog/<?= $certId ?>/<?= (int)$review['item']['payload']['exam_version_id'] ?>/<?= h($review['item']['kind']) ?>?draft=<?= $id ?>">個別編集</a>
            <?php endif; ?>
        </div>
    </article>
<?php endforeach; ?>
<?php if ($canApprove) : ?>
    <div id="receipt-approval-submit" class="mt-3" data-approval-actions hidden>
        <label class="d-block mb-2"><input class="form-check-input me-1" name="impact_confirmed"
            type="checkbox" value="1" required disabled>
            選択した明細の差分と影響範囲を確認した<?= $this->Ui->requiredBadge() ?></label>
        <?= $this->element('catalog_authorize') ?>
        <?= $this->element('admin_reauth_button', [
            'label' => '一括承認', 'target' => $cert['name'] . ' ／ 受付ID ' . $receipt['request_uuid'],
            'options' => ['class' => 'btn btn-primary'],
        ]) ?>
    </div>
    <?= $this->Form->end() ?>
<?php endif; ?>
