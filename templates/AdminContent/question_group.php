<?php
$this->assign('title', '大問の全体プレビュー');
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content'], ['block' => true, 'defer' => true]);
$reviewUrl = '/admin/quality?' . http_build_query([
    'panel' => 'manual', 'cert' => $group['certification_id'], 'exam' => $group['exam_version_id'],
    'question_group' => $group['id'],
]);
?>
<h1 class="h4">大問 <?= h($group['code']) ?> 第<?= h($group['version_no']) ?>版</h1>
<p><?= h($group['certification'] . ' / ' . $group['exam']) ?> · <?= $this->element('admin_status', ['status' => $group['status']]) ?></p>
<p><?= $this->Html->link('この大問の品質レビュー・承認', $reviewUrl) ?></p>
<h2 class="h5">共通資料</h2>
<?php if ($group['status'] === 'SUSPENDED') : ?>
    <p>共通資料の公開は停止中です。</p>
<?php else : ?>
    <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $group['body']]) ?>
<?php endif; ?>
<?php if ($assets) : ?>
    <h2 class="h5">共通画像</h2>
    <ul>
        <?php foreach ($assets as $asset) : ?>
        <li><?= h($asset['code']) ?> · <?= h($asset['alt_text']) ?> · <?= h($asset['rights_notes']) ?>
            · <?= $this->element('admin_status', ['status' => $asset['status']]) ?>
            <?php if ($asset['status'] === 'PUBLISHED') : ?>
                <?= $this->Form->create(null, ['url' => '/admin/quality/actions/stop-shared-image']) ?>
                <?= $this->Form->hidden('group_id', ['value' => $group['id']]) ?>
                <?= $this->Form->hidden('group_modified', ['value' => $group['modified']]) ?>
                <?= $this->Form->hidden('media_code', ['value' => $asset['code']]) ?>
                <?= $this->element('admin_reauth_reason', ['options' => ['label' => '共通画像の停止理由', 'maxlength' => 500]]) ?>
                <?= $this->element('admin_reauth_button', ['label' => '共通画像を停止', 'target' => $asset['code']]) ?>
                <?= $this->Form->end() ?>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if (in_array($group['status'], ['PUBLISHED', 'SUPERSEDED', 'SUSPENDED'], true)) : ?>
    <?= $this->Form->create(null, ['url' => '/admin/quality/actions/stop-group']) ?>
    <?= $this->Form->hidden('group_id', ['value' => $group['id']]) ?>
    <?= $this->Form->hidden('group_modified', ['value' => $group['modified']]) ?>
    <?= $this->element('admin_reauth_reason', ['options' => ['label' => '停止理由', 'maxlength' => 500]]) ?>
    <label class="d-block mb-2"><input type="checkbox" name="invalidate" value="1">
        共通資料の重大誤りにより、この大問版の全小問の採点を無効化する</label>
    <?php if ($group['status'] !== 'SUSPENDED') : ?>
        <?= $this->element('admin_reauth_button', ['label' => '大問を停止', 'target' => $group['code']]) ?>
    <?php endif; ?>
    <?= $this->element('admin_reauth_button', ['label' => '共通資料を停止', 'target' => $group['code'],
        'options' => ['formaction' => '/admin/quality/actions/stop-shared-material']]) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
<?php foreach ($members as $member) : ?>
    <section class="border-top py-3">
        <h2 class="h5">小問 <?= h($member['position']) ?> / <?= h($group['member_count']) ?>
            <?= $this->Html->link($member['code'], '/admin/questions?' . http_build_query([
                'id' => $member['question_id'], 'cert' => $group['certification_id'],
            ])) ?> 第<?= h($member['version_no']) ?>版</h2>
        <p><?= $this->element('admin_status', ['status' => $member['version_status']]) ?>
            · 収録 <?= $this->element('admin_status', ['status' => $member['inclusion_status']]) ?></p>
        <?php if (isset($member['question'])) : ?>
            <?php $question = $member['question']; ?>
            <?= $this->element('ui/question_markdown', ['markdown' => $member['preview']['prompt'], 'text' => $question['body']]) ?>
            <ol>
                <?php foreach ($question['choices'] as $choice) : ?>
                    <li><?= $this->element('ui/question_markdown', ['markdown' => $member['preview']['prompt'], 'text' => $choice['body']]) ?>
                        <?= $choice['is_correct'] ? '正解' : '不正解' ?>
                        <?= $this->element('ui/question_markdown', ['markdown' => $member['preview']['feedback'], 'text' => $choice['explanation']]) ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?= $this->element('ui/question_markdown', ['markdown' => $member['preview']['feedback'], 'text' => $question['explanation']]) ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
