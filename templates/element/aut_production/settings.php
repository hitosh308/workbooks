<?php
use App\Service\Admin\AutProduction;
use App\Service\Admin\CatalogImportProduction;

$running = (bool)$system['enabled'];
$limit = (int)$system['daily_question_limit'];
?>
<h2 class="h5">システム共通設定</h2>
<dl class="row text-break">
    <dt class="col-sm-4">自動作問</dt><dd class="col-sm-8"><?= $running ? '有効' : '停止中' ?></dd>
    <dt class="col-sm-4">日次制作上限</dt><dd class="col-sm-8"><?= h($limit) ?>問</dd>
    <dt class="col-sm-4">共通制作スキル</dt><dd class="col-sm-8"><?= h($system['skill_version'] ?? '未設定') ?></dd>
    <dt class="col-sm-4">共通品質ルール</dt><dd class="col-sm-8"><?= h($system['quality_rule_version'] ?? '未設定') ?></dd>
</dl>
<?php if ($owner) : ?>
    <?php if ($deployedSkill !== null && ($system['skill_version'] !== $deployedSkill
        || $system['quality_rule_version'] !== $deployedRule)) : ?>
        <?= $this->Form->create(null, ['url' => $path . '/skill', 'class' => 'mb-4']) ?>
        <?= $this->Form->hidden('deployment', ['value' => $deployedSkill]) ?>
        <?= $this->Form->hidden('expected', ['value' => $system['skill_version'] ?? '']) ?>
        <p class="mb-2">配備済みコミット <code><?= h($deployedSkill) ?></code> ／ 品質ルール <?= h($deployedRule) ?></p>
        <?= $this->element('admin_reauth_button', [
            'label' => '配備済みの共通制作設定を適用', 'target' => $deployedSkill . ' ／ ' . $deployedRule,
            'options' => ['class' => 'btn btn-outline-primary mt-2'],
        ]) ?>
        <?= $this->Form->end() ?>
    <?php elseif ($deployedSkill === null) : ?>
        <p>配備済みの共通制作スキルを確認できません。</p>
    <?php endif; ?>
    <?= $this->element('aut_production/toggle', [
        'operation' => $running ? 'stop' : 'resume', 'enabled' => $running,
        'button' => $running ? 'システム全体を停止' : 'システム全体を再開',
        'id' => 'aut-system', 'profile' => null, 'target' => '自動作問システム全体',
    ]) ?>
    <?= $this->Form->create(null, ['url' => $path . '/limit', 'class' => 'row g-2 align-items-end mb-4']) ?>
    <?= $this->Form->hidden('expected', ['value' => $limit]) ?>
    <div class="col-sm-auto">
        <label class="form-label" for="aut-limit">変更後の日次制作上限（1〜<?= h(AutProduction::MAX_DAILY_LIMIT) ?>問）</label>
        <input class="form-control" id="aut-limit" name="limit" type="number" min="1"
               max="<?= h(AutProduction::MAX_DAILY_LIMIT) ?>" value="<?= h($limit) ?>" required>
    </div>
    <div class="col-auto">
        <?= $this->element('admin_reauth_button', [
            'label' => '上限を変更', 'target' => '自動作問の日次制作上限（問）',
            'options' => ['class' => 'btn btn-outline-primary', 'data-reauth-target-field' => 'limit'],
        ]) ?>
    </div>
    <?= $this->Form->end() ?>
<?php endif; ?>
<h2 class="h5">資格・試験版ごとの作問設定</h2>
<p><?= $this->Html->link('資格情報の一括登録へ', '/admin/catalog/integrated-imports') ?></p>
<?php if ($cert !== null) : ?>
    <p><?= $this->Html->link('全資格の作問設定を表示', $url()) ?></p>
<?php endif; ?>
<?php if ($editions === []) : ?>
    <p>対象の試験版がありません。</p>
<?php endif; ?>
<?php foreach ($editions as $edition) : ?>
    <?php
    $profile = $edition['profile_id'];
    $issues = AutProduction::preparationIssues($edition);
    $enabled = (bool)$edition['enabled'];
    $candidates = $pending[$profile] ?? [];
    ?>
    <section class="border rounded p-3 mb-3 text-break">
        <h3 class="h6"><?= h($edition['cert_name']) ?> ／ <?= h($edition['exam_name']) ?>
            <code><?= h($edition['exam_code']) ?></code></h3>
        <p class="mb-2">
            <?= $issues === [] ? '作問準備完了' : '作問準備不足' ?> ／
            <?= $enabled ? '作問有効' : '作問無効' ?>
            <?php if ($edition['active_revision_no'] !== null) : ?>
                ／ 有効な作問設定 第<?= h($edition['active_revision_no']) ?>版（承認済み）
            <?php endif; ?>
        </p>
        <?php if ($issues !== []) : ?>
            <ul class="mb-2">
                <?php foreach ($issues as $issue) : ?>
                    <li><?= h($issue) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($candidates !== []) : ?>
            <details class="mb-2" <?= $issues !== [] ? 'open' : '' ?>>
                <summary>未承認候補（<?= count($candidates) ?>件）</summary>
                <?php foreach ($candidates as $candidate) : ?>
                    <p class="mb-1">第<?= h($candidate['revision_no']) ?>版</p>
                    <?php
                    $settings = json_decode($candidate['settings'], true, 64, JSON_THROW_ON_ERROR);
                    $warnings = CatalogImportProduction::preparation($settings);
                    ?>
                    <?php if ($warnings !== []) : ?>
                        <ul class="mb-2">
                            <?php foreach ($warnings as $warning) : ?>
                                <li><?= h($warning) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <?php if ($owner && AutProduction::reservable($system, $edition)) : ?>
            <p class="mb-2"><?= $this->Html->link('この試験版の作問を予約',
                $path . '?profile=' . $profile) ?></p>
        <?php endif; ?>
        <?php if ($owner && $profile !== null && ($enabled || $issues === [])) : ?>
            <?= $this->element('aut_production/toggle', [
                'operation' => $enabled ? 'disable' : 'enable', 'enabled' => $enabled,
                'button' => $enabled ? 'この試験版を無効にする' : 'この試験版を有効にする',
                'id' => 'aut-edition-' . $profile, 'profile' => $profile,
                'target' => $edition['cert_name'] . ' ／ ' . $edition['exam_name'],
            ]) ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
