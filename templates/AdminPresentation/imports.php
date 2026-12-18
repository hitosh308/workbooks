<?php
use App\Service\Admin\PresentationCatalog;

$this->assign('title', '表示情報の一括登録');
$json ??= '';
$preview ??= null;
$inputError ??= null;
?>
<?= $this->element('admin_certification_header', ['subtitle' => '表示情報の一括登録']) ?>
<h1>表示情報の一括登録</h1>
<p><a href="/admin/catalog/drafts">下書き・登録履歴</a></p>
<p>資格紹介・試験日程は <code>certification-presentation-1</code>、教材・販売先は <code>certification-materials-1</code> を使用します。</p>
<?php if ($inputError !== null || !empty($preview['errors'])) : ?>
    <section class="alert alert-danger" role="alert">
        <h2 class="h5">入力エラー</h2>
        <ul class="mb-0">
        <?php foreach ($inputError !== null ? [$inputError] : $preview['errors'] as $message) : ?>
            <li class="text-break"><?= h($message) ?></li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if ($preview === null || $preview['errors']) : ?>
<section class="card p-3 p-md-4">
    <?= $this->Form->create(null, ['url' => $path, 'type' => 'file', 'id' => 'catalog-import']) ?>
    <fieldset>
        <legend class="h6">入力方法（いずれか一方）<?= $this->Ui->requiredBadge(group: true) ?></legend>
        <label class="form-label d-block">JSONファイル（UTF-8、1 MiBまで）
            <input class="form-control" type="file" name="catalog_file" accept=".json,application/json">
        </label>
        <label class="form-label d-block mt-3">JSONを貼り付け
            <textarea class="form-control font-monospace" name="catalog_json" rows="10" spellcheck="false"><?= "\n" . h($json) ?></textarea>
        </label>
    </fieldset>
    <button class="btn btn-primary mt-2" name="operation" value="dry-run">Dry Runで確認</button>
    <?= $this->Form->end() ?>
</section>
<?php endif; ?>
<?php if ($preview !== null) : ?>
<section class="mt-4" aria-labelledby="catalog-import-preview">
    <h2 id="catalog-import-preview">Dry Run</h2>
    <p><?= h($preview['cert']['name']) ?>（<?= h($preview['cert']['code']) ?>） · <?= count($preview['plans']) ?>件
        <br>受付ID <span class="text-break"><?= h($preview['requestId']) ?></span></p>
    <?php $labels = ['NEW' => '新規', 'UPDATE' => '更新', 'UNCHANGED' => '変更なし']; ?>
    <?php foreach ($preview['plans'] as $index => $plan) : ?>
        <details class="admin-action mb-2" <?= $index === 0 ? 'open' : '' ?>>
            <summary class="text-break"><?= h($labels[$plan['classification']]) ?> · <?= h(PresentationCatalog::KINDS[$plan['kind']][1]) ?>
                <?= h($plan['payload']['code']) ?> <?= h($plan['scope']['exam']['code'] ?? '') ?>
                <?php if ($plan['holds']) : ?> · 公開保留<?php endif; ?></summary>
            <?= $this->element('catalog_plan', compact('plan')) ?>
        </details>
    <?php endforeach; ?>
    <?php if (!$preview['errors']) : ?>
        <section class="card p-3 p-md-4 mt-4">
            <h3 class="h5">一括で下書き保存</h3>
            <p class="mb-1">公開する明細は保存後に個別承認します。</p>
            <?= $this->Form->create(null, ['url' => $path, 'id' => 'catalog-batch-save', 'autocomplete' => 'off']) ?>
            <textarea name="catalog_json" hidden aria-hidden="true"><?= "\n" . h($json) ?></textarea>
            <?= $this->Form->hidden('plan_hash', ['value' => $preview['planHash']]) ?>
            <?= $this->element('catalog_authorize') ?>
            <?= $this->element('admin_reauth_button', [
                'label' => '下書きとして保存',
                'target' => $preview['cert']['name'] . ' ／ ' . count($preview['plans']) . '件',
                'options' => ['class' => 'btn btn-primary mt-3', 'name' => 'operation', 'value' => 'save-batch'],
            ]) ?>
            <a class="btn btn-outline-secondary mt-3" href="<?= h($path) ?>">入力に戻る</a>
            <?= $this->Form->end() ?>
        </section>
    <?php endif; ?>
</section>
<?php endif; ?>
