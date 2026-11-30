<?php
$this->set('breadcrumbs', [['label' => 'ホーム', 'url' => '/'], ['label' => 'UI部品プレビュー']]);
$page = $this->getRequest()->getQuery('page') === '2' ? 2 : 1;
$route = ['_name' => 'ui-preview', 'screen' => 'components'];
?>
<?= $this->element('ui/preview_links') ?>
<?= $this->element('ui/heading', [
    'title' => '共通UI部品',
    'description' => '開発用サンプル。表示と操作をダミーデータで確認できます。',
]) ?>
<div class="row g-4">
    <section class="col-lg-6">
        <div class="card h-100">
            <div class="card-body p-3 p-md-4">
                <?= $this->element('ui/heading', ['level' => 2, 'title' => 'フォームと操作']) ?>
                <?= $this->Form->create($formContext ?? null, ['url' => $route]) ?>
                <?= $this->Ui->field('name', '資格名', 'text', ['required' => true, 'maxlength' => 80]) ?>
                <?= $this->Ui->field('keyword', '検索語', 'search') ?>
                <?= $this->Ui->field('category', 'カテゴリ', 'select', ['options' => ['it' => 'IT・AI', 'law' => '法律']]) ?>
                <?= $this->Ui->field('note', '備考', 'textarea', ['rows' => 2]) ?>
                <?= $this->Ui->field('include', '旧版も含める', 'checkbox') ?>
                <?= $this->element('ui/choices', [
                    'name' => 'order', 'legend' => '並び順',
                    'choices' => [['id' => 'recent', 'label' => '新しい順'], ['id' => 'name', 'label' => '資格名順']],
                ]) ?>
                <?= $this->element('ui/button', ['label' => '送信する', 'submit' => true]) ?>
                <?= $this->Form->end() ?>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <?= $this->element('ui/button', ['label' => '利用者表示を見る', 'variant' => 'secondary',
                        'url' => ['_name' => 'ui-preview', 'screen' => 'standard']]) ?>
                    <?= $this->element('ui/confirm', [
                        'id' => 'confirm-danger', 'label' => '公開停止を確認', 'title' => '公開を停止しますか？',
                        'description' => '危険操作の表示例です。実際の公開状態は変わりません。', 'danger' => true,
                    ]) ?>
                </div>
            </div>
        </div>
    </section>
    <section class="col-lg-6">
        <div class="card h-100">
            <div class="card-body p-3 p-md-4">
                <?= $this->element('ui/heading', ['level' => 2, 'title' => '学習状況と状態']) ?>
                <?= $this->element('ui/progress', ['label' => '学習進捗', 'completed' => 2, 'total' => 10]) ?>
                <div class="d-flex flex-wrap gap-2 my-3">
                    <?php foreach (['correct', 'incorrect', 'unanswered', 'excluded', 'published', 'draft'] as $status) : ?>
                        <?= $this->element('ui/status', compact('status')) ?>
                    <?php endforeach; ?>
                </div>
                <div class="d-flex flex-wrap gap-4 mb-3">
                    <?= $this->element('ui/accuracy', ['percent' => null]) ?>
                    <?= $this->element('ui/accuracy', ['percent' => 0]) ?>
                </div>
                <?= $this->element('ui/message', ['message' => 'この画面のデータは表示例です。']) ?>
                <?= $this->element('ui/loading', ['label' => '処理中の表示例']) ?>
                <div class="mt-3">
                    <?= $this->element('ui/pagination', [
                        'page' => $page, 'totalPages' => 2,
                        'previousUrl' => $route + ['?' => ['page' => 1]],
                        'nextUrl' => $route + ['?' => ['page' => 2]],
                    ]) ?>
                </div>
                <div class="mt-3">
                    <?= $this->element('ui/empty', ['title' => '該当するデータがありません']) ?>
                </div>
            </div>
        </div>
    </section>
    <section class="col-lg-6">
        <?= $this->element('ui/heading', ['level' => 2, 'title' => '出題形式']) ?>
        <?= $this->Form->create(null) ?>
        <?= $this->element('ui/choices', [
            'name' => 'sample_multiple', 'mode' => 'multiple', 'legend' => '複数選択',
            'choices' => [['id' => 'a', 'label' => '選択肢A'], ['id' => 'b', 'label' => '選択肢B']],
        ]) ?>
        <?= $this->element('ui/choices', [
            'name' => 'sample_true_false', 'legend' => '正誤式',
            'choices' => [['id' => 'true', 'label' => '正しい'], ['id' => 'false', 'label' => '誤り']],
        ]) ?>
        <?= $this->Form->end() ?>
    </section>
    <div class="col-lg-6">
        <?= $this->element('ui/explanation', [
            'confirmed' => true, 'status' => 'correct', 'explanation' => '回答確定済みの別問題に対する解説の表示例です。',
            'sources' => [['title' => 'サンプル資料', 'reference' => '第1章｜2026年度版｜検証日 2026-11-30']],
        ]) ?>
    </div>
    <section class="col-lg-6">
        <?= $this->element('ui/heading', ['level' => 2, 'title' => '教材紹介']) ?>
        <?= $this->element('ui/material', [
            'screenId' => 'S005', 'name' => 'ITパスポート 練習問題集（見本）',
            'certification' => 'ITパスポート', 'version' => '2026年度版',
            'description' => '章ごとに基本用語を確認できる教材の表示例です。',
            'url' => 'https://example.com/',
        ]) ?>
    </section>
    <section class="col-lg-6">
        <?= $this->element('ui/heading', ['level' => 2, 'title' => 'HTTPエラー表示']) ?>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach (\App\Controller\Dev\UiPreviewController::ERROR_CODES as $code) : ?>
                <?= $this->Html->link((string)$code, ['_name' => 'ui-preview', 'screen' => (string)$code], [
                    'class' => 'btn btn-outline-secondary', 'aria-label' => 'HTTP ' . $code . ' 表示例',
                ]) ?>
            <?php endforeach; ?>
        </div>
    </section>
</div>
