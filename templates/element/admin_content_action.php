<?php
use App\Service\Admin\ContentCatalog;
use App\Service\Admin\ContentChanges;
use App\Service\RakutenTextLink;

$exam = (int)($exam ?? 0);
$revision = ContentCatalog::revision($detail, $action, (int)$target, $exam);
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
<?php if ($action === 'attach-material') : ?>
    <label>この試験版に適合する教材のコード <input name="code" required maxlength="64"></label>
<?php elseif (in_array($action, ['save-material', 'save-link'], true)) : ?>
    <?php $isBook = $action === 'save-material';
    $row = $detail[$isBook ? 'materials' : 'links'][$target] ?? [];
    $fields = $isBook ? ['code' => '教材コード', 'title' => '教材名', 'publisher' => '出版社', 'edition' => '対応版',
        'isbn' => 'ISBN', 'description' => '紹介文', 'learning_purpose' => '学習目的', 'image_asset_id' => '許諾画像ID']
        : ['provider' => '販売先コード', 'checked_at' => 'リンク確認日']; ?>
    <?php if ($isBook) : ?>
        <label>教材種別 <select name="material_type"><option value="REFERENCE">参考書</option>
            <option value="WORKBOOK" <?= ($row['material_type'] ?? '') === 'WORKBOOK' ? 'selected' : '' ?>>問題集</option></select></label>
    <?php endif; ?>
    <?php foreach ($fields as $key => $caption) : ?>
        <label class="d-block"><?= h($caption) ?><input class="form-control" name="<?= h($key) ?>"
            type="<?= $key === 'checked_at' ? 'date' : 'text' ?>"
            value="<?= h($key === 'checked_at' ? substr($row[$key] ?? '', 0, 10) : ($row[$key] ?? '')) ?>"></label>
    <?php endforeach; ?>
    <?php if (!$isBook) : ?>
        <?php $isHtml = ($row['affiliate_html'] ?? null) !== null; ?>
        <label class="d-block">登録形式
            <select name="affiliate_format" required>
                <option value="url" <?= $isHtml ? '' : 'selected' ?>>アフィリエイトURL</option>
                <option value="html" <?= $isHtml ? 'selected' : '' ?>>ASP公式HTML</option>
            </select>
        </label>
        <label data-affiliate-format="url" <?= $isHtml ? 'hidden' : '' ?>>アフィリエイトURL
            <input class="form-control" name="affiliate_url" maxlength="<?= RakutenTextLink::URL_LIMIT ?>"
                value="<?= h($isHtml ? '' : ($row['affiliate_url'] ?? '')) ?>" <?= $isHtml ? 'disabled' : 'required' ?>>
        </label>
        <label data-affiliate-format="html" <?= $isHtml ? '' : 'hidden' ?>>ASP公式HTML（楽天テキストのみ）
            <textarea class="form-control" name="affiliate_html" rows="4" maxlength="<?= RakutenTextLink::HTML_LIMIT ?>"
                <?= $isHtml ? 'required' : 'disabled' ?>><?= h($row['affiliate_html'] ?? '') ?></textarea>
        </label>
    <?php endif; ?>
    <label>表示順 <input name="sort_order" type="number" min="0" value="<?= (int)($row['sort_order'] ?? 0) ?>"></label>
    <label>公開状態 <select name="status">
    <?php foreach (['DRAFT' => '下書き', 'PUBLISHED' => '公開', 'SUSPENDED' => '停止'] as $key => $caption) : ?>
        <option value="<?= $key ?>" <?= ($row['status'] ?? 'DRAFT') === $key ? 'selected' : '' ?>><?= h($caption) ?></option>
    <?php endforeach; ?></select></label>
<?php elseif ($action === 'test-settings') : ?>
    <label>実力テストの提供 <select name="enabled">
    <?php foreach ([0 => '停止', 1 => '提供'] as $value => $text) : ?>
        <option value="<?= $value ?>" <?= (int)$detail['exam']['test_enabled'] === $value ? 'selected' : '' ?>><?= $text ?></option>
    <?php endforeach; ?></select></label>
    <label>既定出題数 <select name="count">
    <?php foreach ([10, 20, 50] as $value) : ?>
        <option <?= (int)$detail['exam']['default_test_count'] === $value ? 'selected' : '' ?>><?= $value ?></option>
    <?php endforeach; ?></select></label>
<?php elseif ($action === 'new-version') : ?>
    <p>現在の収録版を下書きに複製します。</p>
    <label>修正区分 <select name="change_type" required><option value="">選択してください</option>
        <option value="MINOR">軽微修正</option><option value="SCORING">採点影響あり</option></select></label>
    <label>変更理由 <input name="change_reason" required maxlength="500"></label>
<?php elseif ($action === 'edit-draft') : ?>
    <?php $v = $detail['versions'][$target]; ?>
    <label for="body-<?= (int)$target ?>">問題文</label>
    <textarea class="form-control" id="body-<?= (int)$target ?>" name="body" required><?= h($v['body']) ?></textarea>
    <label for="explanation-<?= (int)$target ?>">全体解説</label>
    <textarea class="form-control" id="explanation-<?= (int)$target ?>" name="explanation" required><?= h($v['explanation']) ?></textarea>
    <?php foreach ($v['sources'] as $source) : ?>
        <label class="d-block"><?= h($source['title']) ?>の参照箇所
            <input class="form-control" name="references[<?= (int)$source['id'] ?>]" maxlength="255" required value="<?= h($source['reference_location']) ?>">
        </label>
    <?php endforeach; ?>
    <?php foreach ($v['choices'] as $choice) : ?>
        <?php $prefix = 'choices[' . (int)$choice['id'] . ']'; ?>
        <fieldset><legend>選択肢 <?= h($choice['code']) ?></legend>
        <label class="d-block">本文<textarea class="form-control" name="<?= $prefix ?>[body]" required><?= h($choice['body']) ?></textarea></label>
        <label class="d-block">解説<textarea class="form-control" name="<?= $prefix ?>[explanation]"><?= h($choice['explanation']) ?></textarea></label>
        <label>正誤 <select name="<?= $prefix ?>[correct]"><option value="0">不正解</option>
        <option value="1" <?= $choice['is_correct'] ? 'selected' : '' ?>>正解</option></select></label></fieldset>
    <?php endforeach; ?>
<?php endif; ?>
<label class="d-block">操作理由 <select name="reason" required>
<option value="">選択してください</option>
<?php foreach ($reasons as $key => $text) : ?><option value="<?= h($key) ?>"><?= h($text) ?></option><?php endforeach; ?>
</select></label>
<label class="d-block">本人のパスワード（再認証）<input type="password" name="current" required autocomplete="current-password"></label>
<button class="btn <?= $destructive ? 'btn-outline-danger' : 'btn-outline-primary' ?> my-2"><?= h($label) ?></button>
<?= $this->Form->end() ?>
</details>
