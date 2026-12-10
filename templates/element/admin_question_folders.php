<?php if (!$tree['exams']) : ?>
    <p class="mb-0">配下に試験版・未収録の問題はありません。</p>
<?php else : ?>
    <ul class="admin-tree" role="list" aria-label="<?= h($certification['name'] . 'の試験版・未収録の問題') ?>">
    <?php foreach ($tree['exams'] as $exam) : ?>
        <?php
        $toggleId = 'exam-' . $exam['key'];
        $panelId = $toggleId . '-questions';
        $open = $tree['expandedExam'] === $exam['key'];
        ?>
        <li class="admin-tree-branch">
            <?= $this->element('admin_tree_toggle', [
                'toggleId' => $toggleId,
                'panelId' => $panelId,
                'open' => $open,
                'value' => $open ? 0 : $exam['key'],
                'folder' => $exam,
                'countLabel' => $countLabel($exam),
                'parameter' => 'exam',
                'formId' => 'question-exam-toggle',
                'action' => $url . '#' . $toggleId,
            ]) ?>
            <div id="<?= h($panelId) ?>" class="admin-tree-children"<?= $open ? '' : ' hidden' ?>>
            <?php if ($open && !$tree['questions']) : ?>
                <p class="mb-0">配下に問題はありません。</p>
            <?php elseif ($open) : ?>
                <ul class="admin-tree" role="list" aria-label="<?= h($exam['name'] . 'の問題一覧') ?>">
                <?php foreach ($tree['questions'] as $question) : ?>
                    <li class="admin-tree-leaf">
                        <span class="admin-tree-icon admin-tree-file" aria-hidden="true"></span>
                        <div class="admin-tree-leaf-body">
                            <div class="admin-tree-identity">
                                <strong><?= h($question['code']) ?></strong>
                                <?php if ($question['title'] !== null) : ?>
                                    <span><?= h($question['title']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="admin-tree-meta">
                                <?php if (isset($question['version_no'])) : ?>
                                    <span>最新版 第<?= h($question['version_no']) ?>版</span>
                                    <?= $this->element('admin_status', ['status' => $question['status']]) ?>
                                <?php else : ?>
                                    <span>問題版未登録</span>
                                <?php endif; ?>
                                <span>問題版数 <?= h($question['version_count']) ?>版</span>
                                <span><?= isset($question['active_version'])
                                    ? '有効収録版 第' . h($question['active_version']) . '版'
                                    : '有効収録なし' ?></span>
                            </div>
                            <?= $this->Html->link(
                                '詳細を見る',
                                $url . '?' . http_build_query(['cert' => $id, 'id' => $question['id']]),
                                ['class' => 'admin-tree-detail', 'aria-label' => $question['code'] . 'の詳細を見る'],
                            ) ?>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ul>
                <?= $pagination('問題', 'questionPage', $examState, '#' . $toggleId) ?>
            <?php endif; ?>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
