<?php
use App\Service\CategoryIcons;

$key = isset(CategoryIcons::OPTIONS[$iconKey ?? '']) ? $iconKey : CategoryIcons::DEFAULT;
?>
<svg class="category-icon" data-category-icon="<?= h($key) ?>" aria-hidden="true" focusable="false" width="24" height="24"
     viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65"
     stroke-linecap="round" stroke-linejoin="round">
    <path d="<?= h(CategoryIcons::OPTIONS[$key][1]) ?>"/>
</svg>
