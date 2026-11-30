<?php $this->set('administratorLabel', '管理者表示例（ダミー）'); ?>
<?= $this->element('ui/preview_links') ?>
<?= $this->element('ui/heading', ['title' => 'ダッシュボード', 'description' => '共通管理レイアウトの表示例']) ?>
<?= $this->element('ui/heading', ['level' => 2, 'title' => 'コンテンツの状況']) ?>
<div class="row g-3 mb-4">
    <?php foreach (['公開資格' => '2件', '公開問題' => '160問', '承認待ち' => '3件'] as $label => $value) : ?>
        <div class="col-md-4">
            <?= $this->element('ui/card', ['title' => $label, 'description' => $value]) ?>
        </div>
    <?php endforeach; ?>
</div>
<?= $this->element('ui/empty', ['title' => '未対応の誤り報告はありません']) ?>
