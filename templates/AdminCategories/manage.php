<?php
use App\Service\Admin\CategoryManagement;
use App\Service\CategoryIcons;

$deleting = $operation === 'delete';
$creating = $operation === 'create';
$title = match ($operation) {
    'create' => 'カテゴリを登録', 'edit' => 'カテゴリを編集', 'delete' => 'カテゴリを削除',
};
$blocked = $deleting && ($category['certification_count'] || $category['has_children']);
$selected = $category['icon_key'] ?? CategoryIcons::DEFAULT;
$selected = isset(CategoryIcons::OPTIONS[$selected]) ? $selected : CategoryIcons::DEFAULT;
$this->assign('title', $title);
?>
<?= $this->element('admin_content_navigation') ?>
<p><a href="/admin/categories">カテゴリ一覧に戻る</a></p>
<h1><?= h($title) ?></h1>
<?php if ($blocked) : ?>
    <p class="alert alert-warning" role="status">関連資格または子カテゴリがあるため削除できません。</p>
<?php else : ?>
    <?= $this->Form->create(null, ['url' => $path, 'class' => 'mt-3', 'autocomplete' => 'off']) ?>
    <?php if ($revision !== null) : ?>
        <?= $this->Form->hidden('revision', ['value' => $revision]) ?>
    <?php endif; ?>
    <?php if ($deleting) : ?>
        <p class="text-break">「<?= h($category['name']) ?>」（<code><?= h($category['code']) ?></code>）を削除します。</p>
    <?php else : ?>
        <div class="row g-3">
            <div class="col-md-6">
                <?php if ($creating) : ?>
                    <?= $this->Form->control('code', ['label' => 'カテゴリコード', 'maxlength' => 64,
                        'pattern' => '[A-Za-z0-9][A-Za-z0-9_\-]{0,63}', 'required' => true, 'class' => 'form-control',
                        'aria-describedby' => 'category-code-help']) ?>
                    <div class="form-text" id="category-code-help">英数字・ハイフン・アンダースコア。登録後は変更できません。</div>
                <?php else : ?>
                    <span class="form-label d-block">カテゴリコード</span>
                    <code class="d-block text-break"><?= h($category['code']) ?></code>
                <?php endif; ?>
            </div>
            <div class="col-md-6">
                <?= $this->Form->control('name', ['label' => 'カテゴリ名', 'maxlength' => 255, 'required' => true,
                    'value' => $category['name'] ?? '', 'class' => 'form-control']) ?>
            </div>
            <div class="col-md-6">
                <?= $this->Form->control('parent_id', ['label' => '親カテゴリ', 'options' => $parents,
                    'empty' => 'なし', 'value' => $category['parent_id'] ?? '', 'class' => 'form-select']) ?>
            </div>
            <div class="col-6 col-md-3">
                <?= $this->Form->control('sort_order', ['label' => '表示順', 'type' => 'number', 'min' => 0,
                    'max' => CategoryManagement::MAX_SORT_ORDER, 'required' => true, 'value' => $category['sort_order'] ?? 0,
                    'class' => 'form-control']) ?>
            </div>
            <div class="col-6 col-md-3">
                <?= $this->Form->control('status', ['label' => '公開状態', 'options' => CategoryManagement::STATUSES,
                    'value' => $category['status'] ?? 'DRAFT', 'required' => true, 'class' => 'form-select']) ?>
            </div>
        </div>
        <fieldset class="mt-4">
            <legend class="h5">アイコン</legend>
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="catalog-icon bg-primary-subtle text-primary-emphasis" data-category-icon-preview>
                    <?= $this->element('category_icon', ['iconKey' => $selected]) ?>
                </span>
                <span aria-live="polite" data-category-icon-preview-label>
                    選択中のアイコン「<?= h(CategoryIcons::OPTIONS[$selected][0]) ?>」
                </span>
            </div>
            <div class="category-icon-options">
                <?php foreach (CategoryIcons::OPTIONS as $key => [$label]) : ?>
                    <label class="category-icon-option">
                        <input class="form-check-input" type="radio" name="icon_key" value="<?= h($key) ?>"
                               <?= $key === $selected ? 'checked' : '' ?>>
                        <?= $this->element('category_icon', ['iconKey' => $key]) ?>
                        <span><?= h($label) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php $this->Html->script('category-icons', ['block' => true, 'defer' => true]); ?>
    <?php endif; ?>
    <div class="mt-4"><?= $this->element('catalog_authorize', ['prefix' => 'category']) ?></div>
    <button class="btn <?= $deleting ? 'btn-danger' : 'btn-primary' ?> mt-3" type="submit">
        <?= $deleting ? '削除する' : '保存する' ?>
    </button>
    <?= $this->Form->end() ?>
<?php endif; ?>
