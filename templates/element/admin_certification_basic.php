<?php
use App\Service\Admin\PresentationInput;
use App\Service\Question\QuestionMarkdown;

$cert = (int)$certification['id'];
$category = $profile['category'] ?? null;
$source = $profile['category_source_url'] ?? null;
?>
<p class="d-flex flex-wrap gap-2">
    <?php if ($owner) : ?>
        <a class="btn btn-primary" href="/admin/certifications/edit/<?= $cert ?>">基本情報・関連分野を編集</a>
    <?php endif; ?>
    <a class="btn btn-outline-primary" href="/admin/catalog/<?= $cert ?>/0/profile">資格紹介情報を管理</a>
</p>
<h2 class="h4">資格の概要</h2>
<dl class="row text-break">
    <dt class="col-sm-4">概要</dt><dd class="col-sm-8"><?= nl2br(h($certification['description'] ?? '未設定')) ?></dd>
    <dt class="col-sm-4">主催団体</dt><dd class="col-sm-8"><?= h($certification['organization'] ?? '未設定') ?></dd>
    <dt class="col-sm-4">公式サイトURL</dt>
    <dd class="col-sm-8"><?= is_string($certification['official_url']) && QuestionMarkdown::isAllowedLink($certification['official_url'])
        ? $this->Ui->externalLink($certification['official_url'], $certification['official_url'], 'noopener noreferrer')
        : h($certification['official_url'] ?? '未設定') ?></dd>
</dl>
<h2 class="h4">関連分野</h2>
<?php if ($categories) : ?>
    <ul class="list-group mb-4">
        <?php foreach ($categories as $categoryRow) : ?>
            <li class="list-group-item"><?= $this->element('admin_certification_category', ['category' => $categoryRow]) ?></li>
        <?php endforeach; ?>
    </ul>
<?php else : ?>
    <p>関連分野は未設定です。</p>
<?php endif; ?>
<h2 class="h4">資格紹介情報</h2>
<?php if ($profile !== null) : ?>
    <p><?= $this->element('admin_status', ['status' => $profile['status']]) ?></p>
    <dl class="row text-break">
        <dt class="col-sm-4">資格区分</dt><dd class="col-sm-8"><?= h(PresentationInput::CATEGORIES[$category] ?? '未確認') ?></dd>
        <dt class="col-sm-4">出典</dt>
        <dd class="col-sm-8"><?= is_string($source) && QuestionMarkdown::isAllowedLink($source)
            ? $this->Ui->externalLink($source, $source, 'noopener noreferrer') : h($source ?? '未確認') ?></dd>
        <dt class="col-sm-4">確認日</dt><dd class="col-sm-8"><?= h($profile['category_checked_on'] ?? '未確認') ?></dd>
        <dt class="col-sm-4">適用条件・根拠</dt><dd class="col-sm-8"><?= h($profile['category_conditions'] ?? '未確認') ?></dd>
    </dl>
<?php else : ?>
    <p>資格紹介情報は未登録です。</p>
<?php endif; ?>
