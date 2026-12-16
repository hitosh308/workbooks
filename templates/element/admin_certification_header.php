<?php
use App\Service\Admin\ContentCatalog;

$list = '/admin/certifications';
$qualification = $qualification ?? null;
$edition = $edition ?? null;
$tab = $tab ?? 'basic';
$subtitle = $subtitle ?? null;
$base = $qualification === null ? [] : ['cert' => $qualification['id'], 'id' => $qualification['id']];
$editionQuery = $edition === null ? [] : ['exam' => $edition['id']];
?>
<?= $this->element('admin_content_navigation', ['useFieldLabel' => true]) ?>
<nav aria-label="パンくずリスト">
    <ol class="breadcrumb small text-break">
        <li class="breadcrumb-item"><a href="<?= h($list) ?>">資格管理</a></li>
        <?php if ($qualification !== null) : ?>
            <li class="breadcrumb-item"<?= $subtitle === null ? ' aria-current="page"' : '' ?>>
                <?php if ($subtitle === null) : ?>
                    <?= h($qualification['name']) ?>
                <?php else : ?>
                    <a href="<?= h($list . '?' . http_build_query($base + ['tab' => $tab] + $editionQuery)) ?>"><?= h($qualification['name']) ?></a>
                <?php endif; ?>
            </li>
        <?php endif; ?>
        <?php if ($subtitle !== null) : ?>
            <li class="breadcrumb-item active" aria-current="page"><?= h($subtitle) ?></li>
        <?php endif; ?>
    </ol>
</nav>
<?php if ($qualification !== null) : ?>
    <h1 class="text-break"><?= h($qualification['name']) ?></h1>
    <p class="d-flex flex-wrap align-items-center gap-2 text-break">
        <code><?= h($qualification['code']) ?></code>
        <?= $this->element('admin_status', ['status' => $qualification['status']]) ?>
    </p>
    <nav aria-label="資格の管理項目" class="mb-3">
        <ul class="nav nav-tabs flex-wrap">
            <?php foreach (ContentCatalog::CERTIFICATION_TABS as $key => $label) : ?>
                <li class="nav-item">
                    <a class="nav-link<?= $key === $tab ? ' active' : '' ?>"
                        <?= $key === $tab ? 'aria-current="page"' : '' ?>
                        href="<?= h($list . '?' . http_build_query($base + ['tab' => $key] + $editionQuery)) ?>"><?= h($label) ?></a>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>
<?php endif; ?>
