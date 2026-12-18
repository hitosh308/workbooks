<?php
use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;

$this->assign('title', '下書きの個別確認・承認');
$kind = $item['kind'];
$payload = $item['payload'];
$manage = '/admin/catalog/' . (int)$item['certification_id'] . '/' . (int)$payload['exam_version_id'] . '/' . $kind;
$editor = $manage . '?draft=' . (int)$item['id'];
$registered = $manage . ($payload['code'] === null ? '' : '?' . http_build_query(['code' => $payload['code']]));
$pending = $item['status'] === 'DRAFT';
[, $label] = PresentationCatalog::KINDS[$kind];
?>
<?= $this->element('admin_certification_header', [
    'qualification' => $cert, 'edition' => $exam, 'subtitle' => '下書きの個別確認・承認', 'tab' => 'publication',
]) ?>
<h2 class="h4">下書きの個別確認・承認</h2>
<?php if ($exam !== null) : ?>
    <?= $this->element('admin_certification_edition', ['edition' => $exam]) ?>
<?php elseif ((int)$payload['exam_version_id'] > 0) : ?>
    <p>対象試験版 ID <?= (int)$payload['exam_version_id'] ?></p>
<?php endif; ?>
<?php if ($this->getRequest()->getQuery('decided') === '1') : ?>
    <p class="alert alert-success" role="status">明細の決定結果を表示しています。</p>
<?php endif; ?>
<p><?php if (in_array($item['format'], [CatalogImportInput::FORMAT, CatalogImportInput::AUT_FORMAT], true)) : ?>
        <a href="/admin/catalog/drafts/batches/<?= (int)$item['batch_id'] ?>/approval">この受付の明細へ</a>
    <?php else : ?>
        <a href="/admin/catalog/drafts?batch=<?= (int)$item['batch_id'] ?>&amp;cert=<?= (int)$cert['id'] ?>">このバッチの明細へ</a>
    <?php endif; ?>
    · <a href="/admin/catalog/drafts?cert=<?= (int)$cert['id'] ?>">この資格の下書き・登録履歴</a></p>
<section class="card p-3 p-md-4 mb-4" aria-labelledby="catalog-item">
    <h2 class="h5" id="catalog-item"><?= h($label) ?> #<?= (int)$item['id'] ?>
        <?= h($payload['fields']['title'] ?? $payload['code']) ?></h2>
    <p class="mb-1"><?= h(PresentationDecisions::STATES[$item['status']]) ?> · 改訂 <?= (int)$item['revision'] ?></p>
    <p class="mb-1">登録者 <?= h($item['submitter']) ?>
        · <?= h($this->Time->format($item['created'], 'yyyy-MM-dd HH:mm', false, 'Asia/Tokyo')) ?> JST</p>
    <p class="mb-0 text-break">受付ID <?= h($item['request_uuid']) ?></p>
    <?php if (!$pending) : ?>
        <p class="mb-1 mt-2">決定者 <?= h($item['decider']) ?>
            · <?= h($this->Time->format($item['decided_at'], 'yyyy-MM-dd HH:mm', false, 'Asia/Tokyo')) ?> JST
            · <?= h(PresentationCatalog::REASONS[$item['result']['reason']] ?? '') ?></p>
        <p class="mb-0 text-break">決定ID <?= h($item['decision_uuid']) ?></p>
    <?php endif; ?>
</section>
<?php if (!$pending && ($exam !== null || $kind === 'profile')) : ?>
    <p><a class="btn btn-outline-primary" href="<?= h($registered) ?>">登録済み情報を管理</a></p>
<?php endif; ?>
<?php if ($pending) : ?>
    <p><a class="btn btn-outline-primary" href="<?= h($editor) ?>">個別編集画面で補完</a></p>
    <?php if ($conflict !== null) : ?>
        <p class="alert alert-warning" role="alert"><?= h($conflict) ?></p>
    <?php endif; ?>
    <?php if ($plan !== null) : ?>
        <section class="card p-3 p-md-4 mb-4" aria-labelledby="catalog-approval-diff">
            <h3 class="h5" id="catalog-approval-diff">変更差分</h3>
            <?php if ($plan['classification'] === 'UNCHANGED') : ?><p>変更なし</p><?php endif; ?>
            <?php if ($plan['kind'] === 'materials') : ?>
                <?php if ($plan['image'] !== null) : ?>
                    <img class="ui-material-image mb-2" src="/admin/catalog/images/<?= rawurlencode($plan['image']['code']) ?>"
                        alt="<?= h($plan['image']['alt_text']) ?>">
                <?php else : ?><span class="ui-material-image mb-2" aria-label="代替画像">教材</span><?php endif; ?>
            <?php endif; ?>
            <?= $this->element('catalog_plan', compact('plan')) ?>
        </section>
        <?php if ($owner && !$plan['holds']) : ?>
            <section class="card p-3 p-md-4 mb-4">
                <h3 class="h5">個別承認</h3>
                <?= $this->Form->create(null, ['url' => $path, 'id' => 'catalog-approve', 'autocomplete' => 'off']) ?>
                <?= $this->Form->hidden('decision_id', ['value' => $decisionId]) ?>
                <?= $this->Form->hidden('draft_revision', ['value' => $item['revision']]) ?>
                <?= $this->Form->hidden('plan_hash', ['value' => $plan['planHash']]) ?>
                <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="impact_confirmed"
                    value="1" required> この明細の差分と影響範囲を確認した<?= $this->Ui->requiredBadge() ?></label>
                <?php if ($plan['requiresRepublish']) : ?>
                    <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="republish"
                        value="1" required> 停止済み情報を再公開する<?= $this->Ui->requiredBadge() ?></label>
                <?php endif; ?>
                <?php if (($plan['data']['material_type'] ?? null) === 'YOUTUBE') : ?>
                    <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="video_confirmed"
                        value="1" required> YouTube動画が現在公開されていることを確認した<?= $this->Ui->requiredBadge() ?></label>
                <?php endif; ?>
                <?= $this->element('catalog_authorize') ?>
                <?= $this->element('admin_reauth_button', [
                    'label' => 'この明細を承認して公開', 'target' => $label . ' #' . $item['id'] . ' ／ ' . $cert['name'],
                    'options' => ['class' => 'btn btn-primary mt-3', 'name' => 'operation', 'value' => 'approve'],
                ]) ?>
                <?= $this->Form->end() ?>
            </section>
        <?php elseif (!$owner) : ?>
            <p>公開にはOWNERの承認が必要です。</p>
        <?php endif; ?>
    <?php endif; ?>
    <details class="admin-action admin-caution">
        <summary>この下書きを取消</summary>
        <?= $this->Form->create(null, ['url' => $path, 'id' => 'catalog-cancel', 'autocomplete' => 'off']) ?>
        <?= $this->Form->hidden('decision_id', ['value' => $cancelId]) ?>
        <?= $this->Form->hidden('draft_revision', ['value' => $item['revision']]) ?>
        <?= $this->Form->hidden('plan_hash', ['value' => $cancelHash]) ?>
        <?= $this->element('catalog_authorize') ?>
        <?= $this->element('admin_reauth_button', [
            'label' => 'この下書きを取消', 'target' => $label . ' #' . $item['id'] . ' ／ ' . $cert['name'],
            'options' => ['class' => 'btn btn-outline-danger mt-3', 'name' => 'operation', 'value' => 'cancel'],
        ]) ?>
        <?= $this->Form->end() ?>
    </details>
<?php endif; ?>
