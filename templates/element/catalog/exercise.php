<section class="card p-3 p-md-4 catalog-menu" aria-labelledby="catalog-exercise">
    <h2 class="h4 mb-0" id="catalog-exercise">無料問題演習</h2>
    <?php if ($selected) : ?>
        <?php if ($version) : ?>
            <?= $this->element('ui/button', ['label' => '資格詳細へ', 'url' => $path]) ?>
        <?php elseif ($count > 0) : ?>
            <?= $this->element('ui/practice_post', [
                'url' => '/learning', 'operationKind' => 'start', 'label' => 'クイック演習（全分野から5問）',
                'fields' => ['actor' => $actor, 'mode' => 'PRACTICE',
                    'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                    'question_count' => 5, 'quick' => 1],
            ]) ?>
            <div class="catalog-exercise-actions">
                <?= $this->element('ui/button', ['label' => '演習設定', 'variant' => 'secondary',
                    'url' => '/practice/setup?' . $selection]) ?>
                <?php if ($selected['test_enabled']) : ?>
                    <?= $this->element('ui/button', ['label' => '実力テスト', 'variant' => 'secondary',
                        'url' => '/mock-test/setup?' . $selection]) ?>
                <?php endif; ?>
            </div>
            <p class="small text-body-secondary mb-0">ログインなしでも利用できます。</p>
        <?php else : ?>
            <p class="mb-0">収録問題は準備中です。演習は開始できません。</p>
        <?php endif; ?>
        <?php if (!$version && !$selected['test_enabled']) : ?>
            <p class="small text-body-secondary mb-0">この試験版では実力テストを提供していません。</p>
        <?php endif; ?>
        <div class="catalog-exercise-actions">
            <?= $this->element('ui/button', ['label' => '復習メニュー', 'variant' => 'secondary',
                'url' => '/review?' . $reviewSelection]) ?>
            <?php if (!empty($examLearning['sessions'])) : ?>
                <?= $this->Html->link(
                    'この試験版の演習の続きへ',
                    ($examLearning['sessions'][0]['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/')
                        . rawurlencode($examLearning['sessions'][0]['id']),
                    ['class' => 'btn btn-outline-primary'],
                ) ?>
            <?php endif; ?>
        </div>
        <?= $this->Html->link('学習状況・出題分野', '#catalog-learning', ['class' => 'catalog-source-link']) ?>
    <?php else : ?>
        <p class="mb-0">演習は準備中です。</p>
    <?php endif; ?>
</section>
