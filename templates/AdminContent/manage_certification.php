<?php
use App\Service\Admin\CertificationManagement;

$creating = $certification === null;
$title = $creating ? '資格を登録' : '資格を編集';
$this->assign('title', $title);
?>
<?= $this->element('admin_certification_header', ['qualification' => $certification, 'subtitle' => $title]) ?>
<?php if ($creating) : ?><h1><?= h($title) ?></h1><?php else : ?><h2 class="h4"><?= h($title) ?></h2><?php endif; ?>
<?php if ($creating) : ?>
    <p>新しい資格は下書きとして登録されます。</p>
<?php elseif ($certification['status'] === 'PUBLISHED') : ?>
    <p>公開画面では、保存した基本情報と公開中の関連分野が反映されます。</p>
<?php endif; ?>
<?= $this->Form->create(null, ['url' => $path, 'class' => 'mt-3', 'autocomplete' => 'off']) ?>
<?php if ($revision !== null) : ?>
    <?= $this->Form->hidden('revision', ['value' => $revision]) ?>
<?php endif; ?>
<div class="row g-3">
    <div class="col-md-6">
        <?php if ($creating) : ?>
            <?= $this->Ui->adminControl('code', ['label' => '資格コード', 'maxlength' => 64,
                'pattern' => '[A-Za-z0-9][A-Za-z0-9_\-]{0,63}', 'required' => true,
                'aria-describedby' => 'certification-code-help', 'class' => 'form-control']) ?>
            <div class="form-text" id="certification-code-help">半角英数字で開始。「-」「_」も使用可。登録後は変更できません。</div>
        <?php else : ?>
            <span class="form-label d-block">資格コード</span>
            <code class="d-block text-break"><?= h($certification['code']) ?></code>
        <?php endif; ?>
    </div>
    <div class="col-md-6">
        <?= $this->Ui->adminControl('name', ['label' => '資格名', 'maxlength' => 255, 'required' => true,
            'value' => $certification['name'] ?? '', 'class' => 'form-control']) ?>
    </div>
    <div class="col-12">
        <?= $this->Ui->adminControl('description', ['label' => '概要', 'type' => 'textarea', 'rows' => 4,
            'maxlength' => 12000, 'value' => $certification['description'] ?? '', 'class' => 'form-control']) ?>
    </div>
    <div class="col-md-6">
        <?= $this->Ui->adminControl('organization', ['label' => '主催団体', 'maxlength' => 255,
            'value' => $certification['organization'] ?? '', 'class' => 'form-control']) ?>
    </div>
    <div class="col-md-6">
        <?= $this->Ui->adminControl('official_url', ['label' => '公式サイトURL', 'type' => 'url', 'maxlength' => 2048,
            'placeholder' => 'https://', 'value' => $certification['official_url'] ?? '', 'class' => 'form-control']) ?>
    </div>
</div>
<fieldset class="mt-4">
    <legend class="h4">関連分野</legend>
    <?php if ($categories) : ?>
        <p class="form-text mt-0">登録済みの分野を複数選択できます。</p>
        <div class="list-group">
            <?php foreach ($categories as $category) : ?>
                <label class="list-group-item d-flex align-items-start gap-2">
                    <input class="form-check-input flex-shrink-0" type="checkbox" name="category_ids[]"
                           value="<?= (int)$category['id'] ?>" <?= in_array((int)$category['id'], $selected, true) ? 'checked' : '' ?>>
                    <?= $this->element('admin_certification_category', compact('category')) ?>
                </label>
            <?php endforeach; ?>
        </div>
    <?php else : ?>
        <p>選択できる分野はまだ登録されていません。</p>
    <?php endif; ?>
    <?php if ($selected) : ?>
        <div class="form-check mt-3">
            <input class="form-check-input" type="checkbox" name="confirm_clear" value="1" id="confirm-clear">
            <label class="form-check-label" for="confirm-clear">すべての選択を外し、この資格との関連を全解除する<?= $this->Ui->requiredBadge([['category_ids[]' => false]]) ?></label>
        </div>
    <?php endif; ?>
</fieldset>
<?= $this->element('catalog_authorize') ?>
<input type="hidden" name="category_ids[]" value="<?= h(CertificationManagement::CATEGORY_LIST_END) ?>">
<?= $this->element('admin_reauth_button', [
    'label' => $creating ? '下書きで登録' : '保存する',
    'target' => $creating ? '新規資格' : $certification['code'],
    'options' => ['class' => 'btn btn-primary mt-3', 'data-reauth-action' => $title, 'data-reauth-target-field' => 'name'],
]) ?>
<?= $this->Form->end() ?>
