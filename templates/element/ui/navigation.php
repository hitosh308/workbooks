<nav aria-label="<?= h($label) ?>" class="<?= h($class ?? '') ?>">
    <ul class="nav ui-nav">
        <?php foreach ($items as $item) : ?>
            <li class="nav-item">
                <?php if (isset($item['url'])) : ?>
                    <?php
                    $icon = is_string($item['url']) ? ($icons[$item['url']] ?? null) : null;
                    $title = $icon === null ? $item['label'] : $this->element('ui/navigation_icon', [
                        'path' => $icon, 'label' => $item['label'],
                    ]);
                    ?>
                    <?= $this->Html->link($title, $item['url'], [
                        'class' => 'nav-link',
                        'aria-current' => ($item['active'] ?? false) ? 'page' : null,
                        'escapeTitle' => $icon === null,
                    ]) ?>
                <?php else : ?>
                    <span class="nav-link ui-unavailable" aria-disabled="true">
                        <?= h($item['label']) ?><span class="ui-nav-note">準備中</span>
                    </span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
