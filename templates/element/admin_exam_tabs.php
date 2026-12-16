<?php
use App\Service\Admin\ContentCatalog;
?>
<nav aria-label="試験版の管理項目" class="mb-4">
    <ul class="nav nav-tabs flex-wrap">
        <?php foreach (ContentCatalog::EXAM_VERSION_TABS as $key => $label) : ?>
            <li class="nav-item">
                <a class="nav-link<?= $examTab === $key ? ' active' : '' ?>"
                    <?= $examTab === $key ? 'aria-current="page"' : '' ?>
                    href="<?= h($examUrl . '&tab=' . $key) ?>"><?= h($label) ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
