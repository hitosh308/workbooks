<?php
use App\Service\Admin\ContentCatalog;

$this->assign('title', $certification['name'] . ' | 資格管理');
$cert = (int)$certification['id'];
$exam = (int)($edition['id'] ?? 0);
$catalog = '/admin/catalog/' . $cert . '/' . $exam;
$examUrl = '/admin/exam-versions?' . http_build_query(['cert' => $cert, 'id' => $exam]);
$history = '/admin/catalog/drafts?cert=' . $cert;
$questionScope = http_build_query(['cert' => $cert, 'exam' => $edition['id'] ?? null]);
?>
<?= $this->element('admin_certification_header', ['qualification' => $certification] + compact('tab', 'edition')) ?>
<?php if ($tab === 'exam' || $tab === 'materials') : ?>
    <?php if ($edition === null) : ?>
        <h2 class="h4"><?= h(ContentCatalog::CERTIFICATION_TABS[$tab]) ?></h2>
        <p>試験版が登録されていません。</p>
        <p><a href="/admin/exam-versions">試験版管理へ</a></p>
        <?php return; ?>
    <?php endif; ?>
    <?php if (count($editions) > 1) : ?>
        <form action="/admin/certifications" method="get" class="admin-filter" aria-label="管理対象の試験版を変更">
            <input type="hidden" name="cert" value="<?= $cert ?>">
            <input type="hidden" name="id" value="<?= $cert ?>">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <div class="input">
                <label for="certification-exam">管理対象の試験版</label>
                <select class="form-select pe-5" id="certification-exam" name="exam">
                    <?php foreach ($editions as $option) : ?>
                        <option value="<?= (int)$option['id'] ?>"<?= $option['id'] == $exam ? ' selected' : '' ?>>
                            <?= h($option['name'] . '（' . $option['code'] . '）') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn-outline-primary" type="submit">表示する</button>
        </form>
    <?php endif; ?>
    <?= $this->element('admin_certification_edition', compact('edition')) ?>
<?php endif; ?>

<?php if ($tab === 'basic') : ?>
    <?= $this->element('admin_certification_basic', compact('certification', 'categories', 'profile', 'owner')) ?>
<?php elseif ($tab === 'exam') : ?>
    <h2 class="h4">試験概要</h2>
    <dl class="row">
        <dt class="col-sm-4">適用期間</dt>
        <dd class="col-sm-8"><?= h($edition['valid_from'] ?? '指定なし') ?> 〜 <?= h($edition['valid_to'] ?? '指定なし') ?></dd>
        <dt class="col-sm-4">標準試験版</dt>
        <dd class="col-sm-8"><?= $exam === (int)$certification['default_exam_version_id'] ? '指定あり' : '指定なし' ?></dd>
        <dt class="col-sm-4">実力テスト</dt>
        <dd class="col-sm-8"><?= $edition['test_enabled'] ? '提供' : '停止' ?>（既定 <?= (int)$edition['default_test_count'] ?> 問）</dd>
    </dl>
    <ul class="list-inline">
        <li class="list-inline-item"><a href="<?= h($examUrl) ?>">試験版管理へ</a></li>
        <li class="list-inline-item"><a href="<?= h($examUrl . '&tab=scope') ?>">出題分野・知識項目を参照</a></li>
        <li class="list-inline-item"><a href="<?= h('/admin/imports?' . $questionScope) ?>">問題管理の一括登録へ</a></li>
    </ul>
    <h2 class="h4">試験版別の指標</h2>
    <?php if ($metrics !== null) : ?>
        <p><?= $this->element('admin_status', ['status' => $metrics['status']]) ?></p>
        <?= $this->element('catalog/metrics', compact('metrics')) ?>
    <?php else : ?>
        <p>指標は未登録です。</p>
    <?php endif; ?>
    <p class="mt-3"><a class="btn btn-outline-primary" href="<?= h($catalog . '/metrics') ?>">試験指標を管理</a></p>
    <h2 class="h4">試験日程・申込期間</h2>
    <?= $this->element('admin_presentation_records', [
        'kind' => 'schedule', 'records' => $schedule, 'recordsLabel' => '試験日程・申込期間',
        'url' => fn(array $query) => $catalog . '/schedule?' . http_build_query($query),
    ]) ?>
    <p><a class="btn btn-outline-primary" href="<?= h($catalog . '/schedule') ?>">試験日程を管理</a></p>
<?php elseif ($tab === 'materials') : ?>
    <h2 class="h4">対応教材</h2>
    <?= $this->element('admin_presentation_records', [
        'kind' => 'materials', 'records' => $materials, 'recordsLabel' => '対応教材',
        'url' => fn(array $query) => $catalog . '/materials?' . http_build_query($query),
    ]) ?>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-primary" href="<?= h($catalog . '/materials') ?>">教材・販売先を管理</a>
        <a class="btn btn-outline-primary" href="<?= h($catalog . '/images') ?>">教材画像を管理</a>
        <a class="btn btn-outline-primary" href="<?= h($examUrl . '&panel=materials') ?>">対応教材の関連付け・解除</a>
    </div>
<?php else : ?>
    <h2 class="h4">資格の公開状態</h2>
    <p><?= $this->element('admin_status', ['status' => $certification['status']]) ?></p>
    <?php if ($certification['status'] === 'PUBLISHED') : ?>
        <?= $this->element('admin_content_action', [
            'action' => 'stop-certification', 'target' => $cert, 'label' => '資格を停止',
            'cert' => $cert, 'id' => $cert, 'detail' => $detail, 'section' => 'certifications',
        ]) ?>
    <?php endif; ?>
    <ul class="list-inline mt-3">
        <li class="list-inline-item"><a href="<?= h('/admin/imports?' . $questionScope) ?>">問題管理の一括登録へ</a></li>
        <li class="list-inline-item"><a href="<?= h('/admin/quality?' . $questionScope) ?>">問題管理の品質・公開管理へ</a></li>
    </ul>
    <h2 class="h4">表示情報の承認待ち・下書き</h2>
    <?php if ($pending === []) : ?>
        <p>この資格の下書きはありません。</p>
    <?php else : ?>
        <?php $labels = array_column(\App\Service\Admin\PresentationCatalog::KINDS, 1, 0); ?>
        <ul>
            <?php foreach ($pending as $item) : ?>
                <li><a href="/admin/catalog/drafts/<?= (int)$item['id'] ?>"><?= h($item['title'] ?? $labels[$item['kind']]) ?> #<?= (int)$item['id'] ?></a></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <ul class="list-inline">
        <li class="list-inline-item"><a href="<?= h($history . '&status=DRAFT') ?>">この資格の下書きをすべて表示</a></li>
        <li class="list-inline-item"><a href="<?= h($history) ?>">承認・取消の履歴</a></li>
        <li class="list-inline-item"><a href="<?= h($history . '&view=receipts') ?>">登録受付の履歴</a></li>
    </ul>
<?php endif; ?>
