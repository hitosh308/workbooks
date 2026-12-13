<section class="card p-3 p-md-4 catalog-menu" aria-labelledby="catalog-exercise">
    <h2 class="h4 mb-0" id="catalog-exercise">無料問題演習</h2>
    <?php if ($selected) : ?>
        <p class="mb-1">
            <?= h($selected['name']) ?><?= $version ? '' : '（標準公開版）' ?>
            <span class="d-block">演習可能 <strong>公開 <?= h($count) ?>問</strong></span>
        </p>
        <?php if ($count > 0) : ?>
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
        <?php if (!$selected['test_enabled']) : ?>
            <p class="small text-body-secondary mb-0">この試験版では実力テストを提供していません。</p>
        <?php endif; ?>
        <div class="catalog-exercise-actions">
            <?= $this->element('ui/button', ['label' => '復習メニュー', 'variant' => 'secondary',
                'url' => '/review?' . $selection]) ?>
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
        <p class="mb-0">標準公開版は未設定です。公開中の試験版がある場合は、下の一覧から選べます。</p>
    <?php endif; ?>
    <?php if ($versions) : ?>
        <?= $this->Html->link('試験版を選ぶ', '#catalog-versions', ['class' => 'catalog-source-link']) ?>
    <?php endif; ?>
</section>
