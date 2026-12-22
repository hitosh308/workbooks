<?php
use App\Service\Question\QuestionMarkdown;

$this->assign('title', '根拠資料の公開リンク');
$settings = [
    'public_url' => ['label' => '公開リンクURL', 'type' => 'url', 'maxlength' => 2048],
    'link_conditions' => ['label' => 'リンク掲載条件', 'type' => 'textarea', 'maxlength' => 2000],
    'link_basis' => ['label' => '確認根拠', 'type' => 'textarea', 'maxlength' => 2000],
];
?>
<?= $this->element('admin_content_navigation') ?>
<h1>根拠資料の公開リンク</h1>
<p><?= h($source['title']) ?>（<code><?= h($source['code']) ?></code>）</p>
<dl class="text-break">
    <dt>内部検証用URL</dt>
    <dd><?= QuestionMarkdown::isAllowedLink($source['url'])
        ? $this->Ui->externalLink($source['url'], $source['url'], 'noopener noreferrer') : h($source['url']) ?></dd>
    <?php if (!$owner) : ?>
        <?php foreach ($settings as $field => $options) : ?>
            <dt><?= h($options['label']) ?></dt>
            <dd><?= h($source[$field] ?? '未設定') ?></dd>
        <?php endforeach; ?>
    <?php endif; ?>
</dl>
<?php if ($owner) : ?>
    <?= $this->Form->create(null, ['url' => $path, 'autocomplete' => 'off']) ?>
    <?= $this->Form->hidden('revision', ['value' => $revision]) ?>
    <p>公開リンクURLを空欄にすると、すべての参照先の利用者画面で資料名と参照箇所を表示します。
        リンクを掲載する場合は、選んだURLの掲載条件と確認根拠を記録してください。</p>
    <?php foreach ($settings as $field => $options) : ?>
        <div class="mb-3">
            <?= $this->Ui->adminControl($field, $options + ['value' => $source[$field], 'class' => 'form-control']) ?>
        </div>
    <?php endforeach; ?>
    <?= $this->element('catalog_authorize') ?>
    <?= $this->element('admin_reauth_button', [
        'label' => '保存する',
        'target' => $source['code'] . ' ／ ' . $source['title'],
        'options' => ['class' => 'btn btn-primary mt-3', 'data-reauth-action' => '根拠資料の公開リンクを変更'],
    ]) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
