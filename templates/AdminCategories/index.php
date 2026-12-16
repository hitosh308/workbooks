<?php
use App\Service\Admin\CategoryManagement;

$this->assign('title', 'カテゴリ管理');
?>
<?= $this->element('admin_content_navigation') ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="mb-0">カテゴリ管理</h1>
    <?php if ($owner) : ?>
        <a class="btn btn-primary" href="/admin/categories/create">カテゴリを登録</a>
    <?php endif; ?>
</div>
<?= $this->Form->create(null, ['type' => 'get', 'url' => '/admin/categories', 'class' => 'mb-4']) ?>
<div class="row g-2 align-items-end">
    <div class="col-sm-7 col-xl-5">
        <label class="form-label" for="category-query">カテゴリ名・コード</label>
        <?= $this->Form->search('q', ['id' => 'category-query', 'value' => $keyword,
            'maxlength' => 255, 'class' => 'form-control']) ?>
    </div>
    <div class="col-auto">
        <button class="btn btn-outline-primary" type="submit">検索</button>
        <?php if ($keyword !== '') : ?>
            <a class="btn btn-link" href="/admin/categories">検索を解除</a>
        <?php endif; ?>
    </div>
</div>
<?= $this->Form->end() ?>
<p class="text-body-secondary"><?= count($categories) ?>件</p>
<?php if (!$categories) : ?>
    <p>該当するカテゴリはありません。</p>
<?php else : ?>
    <ul class="row row-cols-1 row-cols-md-2 row-cols-xxl-3 g-3 list-unstyled">
        <?php foreach ($categories as $category) :
            $id = (int)$category['id'];
            ?>
            <li class="col">
                <article class="card h-100 text-break">
                    <div class="card-body">
                        <div class="d-flex align-items-start gap-3 mb-3">
                            <span class="catalog-icon bg-primary-subtle text-primary-emphasis">
                                <?= $this->element('category_icon', ['iconKey' => $category['icon_key']]) ?>
                            </span>
                            <div>
                                <h2 class="h5 mt-0 mb-1"><?= h($category['name']) ?></h2>
                                <code><?= h($category['code']) ?></code>
                            </div>
                            <span class="badge text-bg-light ms-auto">
                                <?= h(CategoryManagement::STATUSES[$category['status']] ?? $category['status']) ?>
                            </span>
                        </div>
                        <dl class="row mb-0 small">
                            <dt class="col-5">親カテゴリ</dt><dd class="col-7"><?= h($category['parent_name'] ?? 'なし') ?></dd>
                            <dt class="col-5">表示順</dt><dd class="col-7"><?= (int)$category['sort_order'] ?></dd>
                            <dt class="col-5">関連資格数</dt><dd class="col-7"><?= (int)$category['certification_count'] ?>件</dd>
                        </dl>
                        <?php if ($owner) : ?>
                            <div class="d-flex gap-2 mt-2">
                                <a class="btn btn-sm btn-outline-primary" href="/admin/categories/edit/<?= $id ?>"
                                   aria-label="<?= h($category['name']) ?>を編集">編集</a>
                                <?php if (!$category['certification_count'] && !$category['has_children']) : ?>
                                    <a class="btn btn-sm btn-outline-danger" href="/admin/categories/delete/<?= $id ?>"
                                       aria-label="<?= h($category['name']) ?>を削除">削除</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </article>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
