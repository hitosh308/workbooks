<?php
use App\Service\Admin\CatalogImportInput;

$this->assign('title', '資格情報の一括登録');
$json ??= '';
$preview ??= null;
$message ??= null;
$reviewed = isset($preview['confirmation']);
?>
<?= $this->element('admin_certification_header', ['subtitle' => '資格情報の一括登録']) ?>
<h1>資格情報の一括登録</h1>
<p><a href="/admin/catalog/drafts">下書き・登録履歴</a></p>

<?php if ($message !== null) : ?>
    <p class="alert alert-danger text-break" role="alert"><?= h($message) ?></p>
<?php endif; ?>

<?php if ($preview !== null) : ?>
    <?= $this->element('catalog_integrated_preview', compact('preview')) ?>
<?php endif; ?>

<?php if (!$reviewed) : ?>
    <section class="card p-3 p-md-4 mt-3" aria-labelledby="catalog-input-heading">
        <h2 class="h5" id="catalog-input-heading">JSON入力</h2>
        <p>UTF-8のJSONを1資格分ずつ登録できます（2 MiBまで）。作問設定を含める場合は
            <code><?= h(CatalogImportInput::AUT_FORMAT) ?></code> を使用してください。
            <code><?= h(CatalogImportInput::FORMAT) ?></code> も利用できます。</p>
        <p>資格に関連付ける分野は<a href="/admin/categories">分野管理</a>で事前に登録してください。</p>
        <ul class="list-inline">
            <li class="list-inline-item"><a href="<?= h($path) ?>/examples/create-v2">新規登録のサンプル（JSON）</a></li>
            <li class="list-inline-item"><a href="<?= h($path) ?>/examples/patch-v2">差分更新のサンプル（JSON）</a></li>
        </ul>
        <?= $this->Form->create(null, ['url' => $path, 'type' => 'file', 'id' => 'integrated-import-input']) ?>
        <fieldset>
            <legend class="h6">入力方法（いずれか一方）<?= $this->Ui->requiredBadge(group: true) ?></legend>
            <label class="form-label" for="integrated-file">JSONファイルを選択</label>
            <input class="form-control" type="file" id="integrated-file" name="catalog_file" accept=".json,application/json">
            <label class="form-label mt-3" for="integrated-json">または、JSONテキストを貼り付け</label>
            <textarea class="form-control font-monospace" id="integrated-json" name="catalog_json" rows="12"
                spellcheck="false"><?= "\n" . h($json) ?></textarea>
        </fieldset>
        <button class="btn btn-primary mt-3" name="operation" value="dry-run">Dry Runで確認</button>
        <?= $this->Form->end() ?>
    </section>
<?php else : ?>
    <?php $payload = base64_encode($json); ?>
    <section class="card p-3 p-md-4 mt-4" aria-labelledby="catalog-confirm-heading">
        <h2 class="h5" id="catalog-confirm-heading">確定登録</h2>
        <p>公開中のマスターへの変更は確定と同時に反映されます。表示情報は下書きに保存され、公開には個別承認が必要です。</p>
        <?php if (in_array('aut_production', array_column($preview['details'], 'type'), true)) : ?>
            <p>作問準備が完了した設定は確定と同時に承認します。準備不足の候補は未承認で保存します。</p>
        <?php endif; ?>
        <?php if ($owner) : ?>
            <?= $this->Form->create(null, [
                'url' => $path, 'type' => 'file', 'id' => 'integrated-import-confirm', 'autocomplete' => 'off',
            ]) ?>
            <?= $this->Form->hidden('operation', ['value' => 'confirm']) ?>
            <?= $this->Form->hidden('catalog_payload', ['value' => $payload]) ?>
            <?= $this->Form->hidden('confirmation', ['value' => $preview['confirmation']]) ?>
            <?= $this->Form->hidden('proof', ['value' => $proof]) ?>
            <?= $this->element('catalog_authorize', ['prefix' => 'integrated']) ?>
            <button class="btn btn-primary mt-3" type="submit">確認した内容で確定登録</button>
            <?= $this->Form->end() ?>
            <?= $this->Html->scriptBlock(<<<'JS'
                (() => {
                    const form = document.querySelector('#integrated-import-confirm');
                    const button = form.querySelector('button[type="submit"]');
                    form.addEventListener('submit', (event) => {
                        if (button.disabled) {
                            event.preventDefault();
                        }
                        button.disabled = true;
                    });
                    window.addEventListener('pageshow', () => { button.disabled = false; });
                })();
                JS, ['block' => true]) ?>
        <?php else : ?>
            <p class="mb-0">確定登録はOWNERが行います。</p>
        <?php endif; ?>
        <?= $this->Form->create(null, ['url' => $path, 'type' => 'file', 'id' => 'integrated-import-edit']) ?>
        <?= $this->Form->hidden('catalog_payload', ['value' => $payload, 'id' => 'integrated-edit-payload']) ?>
        <button class="btn btn-outline-secondary mt-3" name="operation" value="edit">入力に戻る</button>
        <?= $this->Form->end() ?>
    </section>
<?php endif; ?>
