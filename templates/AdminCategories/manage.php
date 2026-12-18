<?php
use App\Service\Admin\CategoryManagement;
use App\Service\CategoryIcons;

$deleting = $operation === 'delete';
$creating = $operation === 'create';
$title = match ($operation) {
    'create' => '分野を登録', 'edit' => '分野を編集', 'delete' => '分野を削除',
};
$blocked = $deleting && ($category['certification_count'] || $category['has_children']);
$selected = $category['icon_key'] ?? CategoryIcons::DEFAULT;
$selected = isset(CategoryIcons::OPTIONS[$selected]) ? $selected : CategoryIcons::DEFAULT;
$this->assign('title', $title);
?>
<?= $this->element('admin_content_navigation') ?>
<p><a href="/admin/categories">分野一覧に戻る</a></p>
<h1><?= h($title) ?></h1>
<?php if ($blocked) : ?>
    <p class="alert alert-warning" role="status">関連資格または子分野があるため削除できません。</p>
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
                    <?= $this->Ui->adminControl('code', ['label' => '分野コード', 'maxlength' => 64,
                        'pattern' => '[A-Za-z0-9][A-Za-z0-9_\-]{0,63}', 'required' => true, 'class' => 'form-control',
                        'aria-describedby' => 'category-code-help']) ?>
                    <div class="form-text" id="category-code-help">英数字・ハイフン・アンダースコア。登録後は変更できません。</div>
                <?php else : ?>
                    <span class="form-label d-block">分野コード</span>
                    <code class="d-block text-break"><?= h($category['code']) ?></code>
                <?php endif; ?>
            </div>
            <div class="col-md-6">
                <?= $this->Ui->adminControl('name', ['label' => '分野名', 'maxlength' => 255, 'required' => true,
                    'value' => $category['name'] ?? '', 'class' => 'form-control']) ?>
            </div>
            <div class="col-md-6">
                <?= $this->Ui->adminControl('parent_id', ['label' => '親分野', 'options' => $parents,
                    'empty' => 'なし', 'value' => $category['parent_id'] ?? '', 'class' => 'form-select']) ?>
            </div>
            <div class="col-6 col-md-3">
                <?= $this->Ui->adminControl('sort_order', ['label' => '表示順', 'type' => 'number', 'min' => 0,
                    'max' => CategoryManagement::MAX_SORT_ORDER, 'required' => true, 'value' => $category['sort_order'] ?? 0,
                    'class' => 'form-control']) ?>
            </div>
            <div class="col-6 col-md-3">
                <?= $this->Ui->adminControl('status', ['label' => '公開状態', 'options' => CategoryManagement::STATUSES,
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
    <?= $this->element('catalog_authorize') ?>
    <?= $this->element('admin_reauth_button', [
        'label' => $deleting ? '削除する' : '保存する',
        'target' => $creating ? '新規分野' : $category['code'] . ($deleting ? ' ／ ' . $category['name'] : ''),
        'options' => ['class' => $deleting ? 'btn btn-danger mt-3' : 'btn btn-primary mt-3',
            'data-reauth-action' => $title, 'data-reauth-target-field' => $deleting ? null : 'name'],
    ]) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
