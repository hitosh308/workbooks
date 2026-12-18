<?php
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\ContentChanges;

$exam = (int)($exam ?? 0);
$revision = ContentCatalog::revision($detail, $action, (int)$target, $exam);
$targetLabel = $targetLabel ?? match ($section) {
    'certifications' => $detail['certification']['name'],
    'exam-versions' => $detail['exam']['name'],
    default => $detail['question']['code'] . match ($action) {
        'stop-version', 'edit-draft' => ' 第' . $detail['versions'][$target]['version_no'] . '版',
        'new-version', 'stop-inclusion' => ' ／ 収録 #' . $target,
        default => '',
    },
};
$reasons = ContentChanges::REASONS + ($action === 'stop-version' ? ContentChanges::VERSION_STOPS : []);
if ($action === 'stop-version' && $detail['versions'][$target]['status'] === 'SUSPENDED') {
    $reasons = ContentChanges::stoppedVersionReasons($detail['versions'][$target]);
}
?>
<?php $destructive = str_starts_with($action, 'stop-') || $action === 'detach-material'; ?>
<details class="admin-action<?= $destructive ? ' admin-caution' : '' ?>">
<summary><?= h($label) ?></summary>
<?= $this->Form->create(null, ['url' => '/admin/' . $section . '/actions/' . $action, 'autocomplete' => 'off']) ?>
<?php foreach (compact('cert', 'id', 'target', 'exam', 'revision') as $key => $value) : ?>
    <input type="hidden" name="<?= h($key) ?>" value="<?= h((string)$value) ?>">
<?php endforeach; ?>
<?php if ($action === 'edit-exam') : ?>
    <?php $version = $detail['exam']; ?>
    <label class="d-block">試験版名称<?= $this->Ui->requiredBadge() ?>
        <input class="form-control" name="name" required maxlength="255" value="<?= h($version['name']) ?>">
    </label>
    <div class="row g-3">
        <label class="col-md-6">適用開始日
            <input class="form-control" type="date" name="valid_from" value="<?= h($version['valid_from'] ?? '') ?>">
        </label>
        <label class="col-md-6">適用終了日
            <input class="form-control" type="date" name="valid_to" value="<?= h($version['valid_to'] ?? '') ?>">
        </label>
    </div>
    <p class="small text-body-secondary">適用期間は両端の日付を含みます。空欄は期限の指定なしです。</p>
<?php elseif ($action === 'test-settings') : ?>
    <label>実力テストの提供<?= $this->Ui->requiredBadge() ?> <select name="enabled" aria-required="true">
    <?php foreach ([0 => '停止', 1 => '提供'] as $value => $text) : ?>
        <option value="<?= $value ?>" <?= (int)$detail['exam']['test_enabled'] === $value ? 'selected' : '' ?>><?= $text ?></option>
    <?php endforeach; ?></select></label>
    <label>既定出題数<?= $this->Ui->requiredBadge() ?> <select name="count" aria-required="true">
    <?php foreach ([10, 20, 50] as $value) : ?>
        <option <?= (int)$detail['exam']['default_test_count'] === $value ? 'selected' : '' ?>><?= $value ?></option>
    <?php endforeach; ?></select></label>
<?php elseif ($action === 'new-version') : ?>
    <p>現在の収録版を下書きに複製します。</p>
    <label>修正区分<?= $this->Ui->requiredBadge() ?> <select name="change_type" required><option value="">選択してください</option>
        <option value="MINOR">軽微修正</option><option value="SCORING">採点影響あり</option></select></label>
    <label>変更理由<?= $this->Ui->requiredBadge() ?> <input name="change_reason" required maxlength="500"></label>
<?php elseif ($action === 'edit-draft') : ?>
    <?php $v = $detail['versions'][$target]; ?>
    <label for="body-<?= (int)$target ?>">問題文</label><?= $this->Ui->requiredBadge() ?>
    <textarea class="form-control" id="body-<?= (int)$target ?>" name="body" required><?= h($v['body']) ?></textarea>
    <label for="explanation-<?= (int)$target ?>">全体解説</label><?= $this->Ui->requiredBadge() ?>
    <textarea class="form-control" id="explanation-<?= (int)$target ?>" name="explanation" required><?= h($v['explanation']) ?></textarea>
    <?php foreach ($v['sources'] as $source) : ?>
        <label class="d-block"><?= h($source['title']) ?>の参照箇所<?= $this->Ui->requiredBadge() ?>
            <input class="form-control" name="references[<?= (int)$source['id'] ?>]" maxlength="255" required value="<?= h($source['reference_location']) ?>">
        </label>
    <?php endforeach; ?>
    <?php foreach ($v['choices'] as $choice) : ?>
        <?php $prefix = 'choices[' . (int)$choice['id'] . ']'; ?>
        <fieldset><legend>選択肢 <?= h($choice['code']) ?></legend>
        <label class="d-block">本文<?= $this->Ui->requiredBadge() ?><textarea class="form-control" name="<?= $prefix ?>[body]" required><?= h($choice['body']) ?></textarea></label>
        <label class="d-block">解説<textarea class="form-control" name="<?= $prefix ?>[explanation]"><?= h($choice['explanation']) ?></textarea></label>
        <label>正誤<?= $this->Ui->requiredBadge() ?> <select name="<?= $prefix ?>[correct]" aria-required="true"><option value="0">不正解</option>
        <option value="1" <?= $choice['is_correct'] ? 'selected' : '' ?>>正解</option></select></label></fieldset>
    <?php endforeach; ?>
<?php endif; ?>
<?= $this->element('admin_reauth_reason', ['options' => ['options' => $reasons, 'empty' => '選択してください']]) ?>
<?= $this->element('admin_reauth_button', [
    'label' => $label, 'target' => $targetLabel,
    'options' => ['class' => 'btn ' . ($destructive ? 'btn-outline-danger' : 'btn-outline-primary') . ' my-2'],
]) ?>
<?= $this->Form->end() ?>
</details>
