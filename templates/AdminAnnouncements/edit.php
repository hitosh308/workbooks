<?php
use App\Service\Announcements;

$path = '/admin/announcements';
$target = $path . '/' . ($id === '' ? 'new' : $id);
$editable = $owner || $status === 'DRAFT';
$pageTitle = $id === '' ? 'お知らせの新規登録' : ($editable ? 'お知らせの編集' : 'お知らせの確認');
$this->assign('title', $pageTitle);
?>
<?= $this->element('admin_content_navigation') ?>
<p><?= $this->Html->link('お知らせ管理に戻る', $path) ?></p>
<h1><?= h($pageTitle) ?></h1>
<?php if (isset($message)) : ?>
    <p class="alert alert-danger" role="alert"><?= h($message) ?></p>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => $target . ($status === 'DRAFT' ? '/draft' : '/publish')]) ?>
<?= $this->Form->hidden('revision', ['value' => $revision]) ?>
<fieldset<?= $editable ? '' : ' disabled' ?>>
    <div class="mb-3">
        <?= $this->Ui->adminControl('category', [
            'label' => 'カテゴリ', 'options' => Announcements::CATEGORIES, 'empty' => '選択してください',
            'class' => 'form-select', 'value' => $category, 'required' => true,
        ]) ?>
    </div>
    <div class="mb-3">
        <?= $this->Ui->adminControl('title', [
            'label' => 'タイトル', 'class' => 'form-control', 'value' => $title, 'maxlength' => 160, 'required' => true,
        ]) ?>
    </div>
    <div class="mb-3">
        <?= $this->Ui->adminControl('body', [
            'label' => '本文', 'type' => 'textarea', 'rows' => 8, 'class' => 'form-control',
            'value' => $body, 'maxlength' => 8000, 'required' => true,
        ]) ?>
    </div>
    <div class="mb-3">
        <?= $this->Ui->adminControl('related_url', [
            'label' => '関連リンクURL', 'type' => 'text', 'class' => 'form-control',
            'value' => $related_url, 'maxlength' => 2048, 'aria-describedby' => 'announcement-link-help',
        ]) ?>
        <div id="announcement-link-help" class="form-text">「/」で始まるサイト内のパス、またはHTTPSのURLを入力できます。</div>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-sm">
            <?= $this->Ui->adminControl('starts_at', [
                'label' => '公開開始日時（JST）', 'type' => 'datetime-local', 'step' => 1, 'class' => 'form-control',
                'value' => $starts_at, 'aria-describedby' => 'announcement-start-help',
            ]) ?>
            <div id="announcement-start-help" class="form-text">空欄で公開すると、すぐに掲載されます。</div>
        </div>
        <div class="col-sm">
            <?= $this->Ui->adminControl('ends_at', [
                'label' => '公開終了日時（JST）', 'type' => 'datetime-local', 'step' => 1, 'class' => 'form-control',
                'value' => $ends_at,
            ]) ?>
        </div>
    </div>
</fieldset>
<?php if ($status === 'DRAFT' || $owner) : ?>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php if ($status === 'DRAFT') : ?>
            <?= $this->Form->button('下書き保存', ['class' => 'btn btn-outline-secondary']) ?>
        <?php endif; ?>
        <?php if ($owner) : ?>
            <?= $this->element('admin_reauth_button', [
                'label' => $status === 'PUBLISHED' ? '公開内容を更新' : '公開・予約公開',
                'options' => [
                    'class' => 'btn btn-primary', 'formaction' => $this->Url->build($target . '/publish'),
                    'data-reauth-target-field' => 'title',
                ],
            ]) ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?= $this->Form->end() ?>
<?php if ($owner && $status === 'PUBLISHED') : ?>
    <?= $this->Form->create(null, ['url' => $target . '/stop']) ?>
    <?= $this->Form->hidden('revision', ['value' => $revision]) ?>
    <?= $this->element('admin_reauth_button', [
        'label' => '公開停止', 'target' => $title, 'options' => ['class' => 'btn btn-outline-danger'],
    ]) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
