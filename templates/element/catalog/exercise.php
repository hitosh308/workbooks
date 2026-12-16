<?php $canStart = !$version && $count > 0; ?>
<section class="card catalog-menu" aria-labelledby="catalog-exercise">
    <h2 class="h4 mb-0" id="catalog-exercise">無料問題演習</h2>
    <?php if ($selected) : ?>
        <?php if ($version) : ?>
            <?= $this->element('ui/button', ['label' => '資格詳細へ', 'url' => $path]) ?>
        <?php elseif (!$canStart) : ?>
            <p class="mb-0">収録問題は準備中です。演習は開始できません。</p>
        <?php endif; ?>
        <div class="catalog-exercise-controls">
            <?php if ($canStart) : ?>
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning', 'operationKind' => 'start', 'label' => 'クイック演習（全分野から5問）',
                    'buttonClass' => 'catalog-exercise-button', 'iconPath' => 'M6 4v16l14-8Z',
                    'fields' => ['actor' => $actor, 'mode' => 'PRACTICE',
                        'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                        'question_count' => 5, 'quick' => 1],
                ]) ?>
            <?php endif; ?>
            <div class="catalog-exercise-actions">
                <?php if ($canStart) : ?>
                    <?= $this->element('ui/button', [
                        'label' => '通常演習', 'variant' => 'secondary', 'url' => '/practice/setup?' . $selection,
                        'buttonClass' => 'catalog-exercise-button',
                        'iconPath' => 'M3 6h4m4 0h10M3 12h10m4 0h4M3 18h4m4 0h10M7 4v4m6 2v4m-6 2v4',
                    ]) ?>
                    <?php if ($selected['test_enabled']) : ?>
                        <?= $this->element('ui/button', [
                            'label' => '実力テスト', 'variant' => 'secondary', 'url' => '/mock-test/setup?' . $selection,
                            'buttonClass' => 'catalog-exercise-button',
                            'iconPath' => 'M9 4H6a1 1 0 0 0-1 1v15a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1h-3'
                                . 'M9 3h6v4H9zM9 14l2 2 4-4',
                        ]) ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?= $this->element('ui/button', [
                    'label' => '復習', 'variant' => 'secondary', 'url' => '/review?' . $reviewSelection,
                    'buttonClass' => 'catalog-exercise-button',
                    'iconPath' => 'M12 7v14m0-14C9 4 5 4 2 5v14c3-1 7-1 10 2 3-3 7-3 10-2V5c-3-1-7-1-10 2Z',
                ]) ?>
            </div>
        </div>
        <?php if (!$version && !$selected['test_enabled']) : ?>
            <p class="small text-body-secondary mb-0">この試験版では実力テストを提供していません。</p>
        <?php endif; ?>
        <?php if (!empty($examLearning['sessions'])) : ?>
            <?= $this->Html->link(
                'この試験版の演習の続きへ',
                ($examLearning['sessions'][0]['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/')
                    . rawurlencode($examLearning['sessions'][0]['id']),
                ['class' => 'btn btn-outline-primary align-self-start'],
            ) ?>
        <?php endif; ?>
    <?php else : ?>
        <p class="mb-0">演習は準備中です。</p>
    <?php endif; ?>
</section>
