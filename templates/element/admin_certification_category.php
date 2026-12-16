<?php use App\Service\Admin\CategoryManagement; ?>
<span class="d-flex align-items-start gap-2">
    <span class="catalog-icon bg-primary-subtle text-primary-emphasis flex-shrink-0">
        <?= $this->element('category_icon', ['iconKey' => $category['icon_key']]) ?>
    </span>
    <span class="text-break">
        <strong><?= h($category['name']) ?></strong>
        <?= $this->element('admin_status', [
            'status' => $category['status'],
            'displayLabel' => CategoryManagement::STATUSES[$category['status']] ?? $category['status'],
        ]) ?>
        <span class="d-block small text-body-secondary fw-normal">
            <?= h($category['code']) ?> · 表示順 <?= (int)$category['sort_order'] ?>
            · 親分野 <?= h($category['parent_name'] ?? 'なし') ?>
        </span>
    </span>
</span>
