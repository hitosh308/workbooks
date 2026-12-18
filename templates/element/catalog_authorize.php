<?php
use App\Service\Admin\PresentationCatalog;
?>
<?= $this->element('admin_reauth_reason', ['options' => [
    'options' => PresentationCatalog::REASONS, 'empty' => '選択してください',
]]) ?>
