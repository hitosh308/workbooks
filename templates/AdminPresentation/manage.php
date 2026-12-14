<?php
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationInput;

[, $title] = PresentationCatalog::KINDS[$kind];
$this->assign('title', $title);
$parent = $examId === 0 ? 'certifications' : 'exam-versions';
$parentUrl = '/admin/' . $parent . '?' . http_build_query(['cert' => $certId, 'id' => $examId ?: $certId]);
$record = $state['row'];
$submitted = isset($plan);
$showEditor = $exam === null || $draft !== null || $source !== null || $submitted || $code !== null
    || $this->getRequest()->getQuery('edit') === '1';
$displayBoundary = static fn(?array $boundary): string => $boundary === null ? '未確認'
    : ($boundary['date'] ?? str_replace(['T', '+09:00'], [' ', ''], $boundary['at']));
$confirmed = $copyConfirmed ?? false;
$codeKind = in_array($kind, ['schedule', 'materials', 'images'], true);
$url = fn(array $params): string => $path . '?' . http_build_query($params);
$reasons = PresentationCatalog::REASONS;
$authIndex = 0;
$authFields = function () use ($reasons, &$authIndex): string {
    $authIndex++;

    return $this->Form->control('reason', ['label' => '操作理由', 'options' => $reasons, 'empty' => '選択してください',
        'required' => true, 'class' => 'form-select', 'id' => 'catalog-reason-' . $authIndex])
        . $this->Form->control('current', ['label' => '本人のパスワード（再認証）', 'type' => 'password',
            'required' => true, 'autocomplete' => 'current-password', 'class' => 'form-control', 'id' => 'catalog-password-' . $authIndex]);
};
$stopForm = function (string $label, ?int $offerId = null) use ($path, $code, $revision, $authFields): string {
    return '<details class="admin-action admin-caution"><summary>' . h($label) . '</summary>'
        . $this->Form->create(null, ['url' => $path, 'autocomplete' => 'off'])
        . $this->Form->hidden('code', ['value' => $code])
        . $this->Form->hidden('revision', ['value' => $revision])
        . ($offerId === null ? '' : $this->Form->hidden('offer_id', ['value' => $offerId]))
        . $authFields()
        . $this->Form->button($label, ['name' => 'operation', 'value' => $offerId === null ? 'stop' : 'stop-offer',
            'class' => 'btn btn-outline-danger mt-3'])
        . $this->Form->end() . '</details>';
};
?>
<?= $this->element('admin_content_navigation') ?>
<?php if ($exam === null) : ?>
    <h1><?= h($title) ?></h1>
    <p><a href="<?= h($parentUrl) ?>">資格管理へ戻る</a></p>
    <p><?= h($cert['name']) ?> <span class="text-body-secondary"><?= h($cert['code']) ?></span></p>
<?php else : ?>
    <?= $this->element('admin_exam_header', [
        'certification' => $cert, 'examVersion' => $exam,
        'activeTab' => $kind === 'images' ? 'materials' : $kind, 'reference' => false,
    ]) ?>
    <?php if ($kind === 'materials' || $kind === 'images') : ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php if ($kind === 'images') : ?>
                <a class="btn btn-outline-secondary btn-sm" href="/admin/catalog/<?= $certId ?>/<?= $examId ?>/materials">対応教材一覧へ戻る</a>
            <?php else : ?>
                <a class="btn btn-outline-secondary btn-sm" href="/admin/catalog/<?= $certId ?>/<?= $examId ?>/images">教材画像を管理</a>
                <a class="btn btn-outline-secondary btn-sm" href="<?= h($parentUrl . '&panel=materials') ?>">対応教材の関連付け</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php if ($this->getRequest()->getQuery('saved') === '1') : ?>
<p class="alert alert-success" role="status">下書きを保存しました。</p>
<?php endif; ?>
<?php if ($codeKind) : ?>
<section class="mb-4">
    <h3><?= $kind === 'images' ? '登録済み画像' : ($kind === 'materials' ? '対応教材一覧' : '試験日程一覧') ?></h3>
    <?php if ($records === []) : ?>
        <p>登録済みの情報はありません。</p>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr>
                    <th scope="col"><?= $kind === 'images' ? '画像名' : ($kind === 'materials' ? '教材名' : '開催回') ?></th>
                    <?php if ($kind === 'materials') : ?><th scope="col">種別</th><?php endif; ?>
                    <?php if ($kind === 'schedule') : ?><th scope="col">試験日</th><th scope="col">申込期間</th><?php endif; ?>
                    <th scope="col">状態</th>
                </tr></thead>
                <tbody>
                <?php foreach ($records as $entry) : ?>
                    <tr>
                        <td>
                            <a href="<?= h($url(['code' => $entry['code']])) ?>"><?= h($entry['title'] ?: $entry['code']) ?></a>
                            <div class="small text-body-secondary"><?= h($entry['code']) ?></div>
                        </td>
                        <?php if ($kind === 'materials') : ?>
                            <td><?= h(PresentationInput::MATERIALS[$entry['material_type']] ?? $entry['material_type']) ?></td>
                        <?php endif; ?>
                        <?php if ($kind === 'schedule') : ?>
                            <?php $dates = PresentationInput::occurrenceForInput($entry); ?>
                            <td><?= $entry['kind'] === 'UNANNOUNCED' ? '日程未発表' : h($displayBoundary($dates['exam_starts'])) ?>
                                <?php if ($dates['exam_ends'] !== null && $dates['exam_ends'] !== $dates['exam_starts']) : ?>
                                    〜 <?= h($displayBoundary($dates['exam_ends'])) ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $entry['rolling'] ? '随時受付' : h($displayBoundary($dates['apply_starts']) . ' 〜 ' .
                                $displayBoundary($dates['apply_deadline'])) ?></td>
                        <?php endif; ?>
                        <td><?= $this->element('admin_status', ['status' => $entry['status']]) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if ($code !== null || $draft !== null) : ?>
        <p><a class="btn btn-outline-primary btn-sm" href="<?= h($url(['edit' => 1])) ?>"><?= $kind === 'images' ? '画像を登録' : '新規作成' ?></a></p>
    <?php endif; ?>
    <?php if ($kind === 'materials' || $kind === 'images') : ?>
    <details class="admin-action">
        <summary><?= $kind === 'materials' ? '既存教材をコードで開く' : '既存画像をコードで開く' ?></summary>
        <form method="get" action="<?= h($path) ?>" class="d-flex flex-wrap gap-2 align-items-end">
            <label><?= $kind === 'materials' ? '既存教材コード' : '既存画像コード' ?>
                <input class="form-control" name="code" required maxlength="64" pattern="[A-Za-z0-9_\-]+">
            </label>
            <button class="btn btn-outline-secondary">開く</button>
        </form>
    </details>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($drafts !== []) : ?>
    <?php if ($exam !== null) : ?>
    <details class="admin-action mb-4"<?= $draft !== null ? ' open' : '' ?>>
        <summary>下書き <?= count($drafts) ?> 件</summary>
    <?php else : ?>
    <section class="mb-4"><h2 class="h4">下書き</h2>
    <?php endif; ?>
    <p><a href="/admin/catalog/drafts">下書き・登録履歴</a></p>
    <ul>
    <?php foreach ($drafts as $entry) : ?>
        <li><a href="/admin/catalog/<?= $certId ?>/<?= (int)$entry['editor_exam'] ?>/<?= h($kind) ?>?draft=<?= (int)$entry['id'] ?>"><?= h($codeKind ? $entry['code'] : $title) ?>
            #<?= (int)$entry['id'] ?> · 改訂 <?= (int)$entry['revision'] ?></a>
            · <a href="/admin/catalog/drafts/<?= (int)$entry['id'] ?>">下書きを確認・承認</a></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($exam !== null) : ?></details><?php else : ?></section><?php endif; ?>
<?php endif; ?>
<?php if ($kind === 'metrics' && $record === null) : ?><p>指標は未登録です。</p><?php endif; ?>
<?php if ($record !== null) : ?>
<section class="mb-4">
    <h3><?= $kind === 'metrics' ? '登録済みの指標' : '選択中の登録済み情報' ?></h3>
    <p><?= $this->element('admin_status', ['status' => $record['status']]) ?> <?= h($code) ?></p>
    <?php if ($kind === 'metrics') : ?>
        <dl class="row">
            <dt class="col-sm-4">難易度</dt>
            <dd class="col-sm-8"><?= isset($record['difficulty_level']) ? h($record['difficulty_level'] . ' / 5') : '未確認' ?></dd>
            <dt class="col-sm-4">勉強時間</dt>
            <dd class="col-sm-8"><?= isset($record['study_hours_min']) ? h($record['study_hours_min'] . '〜' .
                $record['study_hours_max'] . ' 時間') : '未確認' ?></dd>
            <dt class="col-sm-4">合格率</dt>
            <dd class="col-sm-8"><?= isset($record['pass_rate_pct']) ? h($record['pass_rate_pct'] . '%') : '未確認' ?></dd>
            <dt class="col-sm-4">受験料</dt>
            <dd class="col-sm-8"><?= isset($record['fee_jpy']) ? h(number_format((int)$record['fee_jpy']) . ' 円') : '未確認' ?></dd>
        </dl>
    <?php endif; ?>
    <?php if ($kind === 'images') : ?>
        <?php if ($previewImage !== null) : ?>
            <img src="/admin/catalog/images/<?= rawurlencode($code) ?>" alt="<?= h($record['alt_text']) ?>"
                class="img-fluid" width="240">
        <?php else : ?>
            <p class="ui-material-image" aria-label="代替画像">教材</p>
        <?php endif; ?>
        <p><?= h($record['alt_text']) ?> · <?= h($record['rights_notes']) ?></p>
    <?php endif; ?>
    <?php if ($draft || $submitted || $source) : ?>
        <p><a href="<?= h($url(['code' => $code])) ?>">登録済みの入力値を開く</a></p>
    <?php endif; ?>
    <?php if (!$draft && !$submitted && $record['status'] !== 'SUSPENDED'
        && ($kind !== 'materials' || $state['edition'] !== null)) : ?>
        <?= $stopForm('登録済み情報を停止') ?>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if (in_array($kind, ['materials', 'images'], true) && $showEditor) : ?>
<section class="mb-4">
    <h2 class="h4">影響する資格・試験版</h2>
    <?php if (!$state['impact']) : ?><p>他の試験版への登録済みの関連付けはありません。</p><?php endif; ?>
    <ul>
    <?php foreach ($state['impact'] as $item) : ?>
        <li><?= h($item['cert_name']) ?>（<?= h($item['cert_code']) ?>） ·
            <?= h($item['exam_name']) ?>（<?= h($item['exam_code']) ?>）
            <?= $this->element('admin_status', ['status' => $item['exam_status']]) ?></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($kind === 'materials' && !$state['edition']) : ?><p>この操作の適用先は現在選択中の試験版です。</p><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($kind === 'images') : ?>
<details class="admin-action mb-4"<?= $this->getRequest()->getQuery('edit') === '1' ? ' open' : '' ?>>
    <summary>画像を登録</summary>
<section class="card p-3 p-md-4 mt-2">
    <h3 class="h5">許諾確認済みの画像を登録</h3>
    <p>差し替える画像は新しいコードで登録し、教材の編集画面でそのコードを指定してください。</p>
    <?= $this->Form->create(null, ['url' => $path, 'type' => 'file', 'autocomplete' => 'off']) ?>
    <div class="row g-3">
        <label class="col-md-6">画像コード<input class="form-control" name="code" required maxlength="64"></label>
        <label class="col-md-6">画像（PNG・JPEG・WebP、8 MiBまで）
            <input class="form-control" type="file" name="image" accept="image/png,image/jpeg,image/webp" required>
        </label>
        <label class="col-12">代替テキスト<input class="form-control" name="alt_text" required maxlength="255"></label>
        <label class="col-12">許諾根拠<textarea class="form-control" name="rights_notes" required maxlength="4000"></textarea></label>
        <label class="col-12"><input class="form-check-input" type="checkbox" name="rights_confirmed" value="1" required>
            画像を掲載する許諾を確認した</label>
    </div>
    <?= $authFields() ?>
    <button class="btn btn-primary mt-3" name="operation" value="upload">画像を下書き登録</button>
    <?= $this->Form->end() ?>
</section>
</details>
<?php else : ?>
    <?php if ($kind === 'metrics' && $copyOptions && !$draft && !$submitted) : ?>
        <details class="admin-action mb-3">
            <summary>別の試験版から指標を複製</summary>
        <form method="get" action="<?= h($path) ?>" class="d-flex flex-wrap align-items-end gap-2 mb-4">
            <label>複製元の試験版
                <select class="form-select" name="copy" required>
                    <option value="">選択してください</option>
                <?php foreach ($copyOptions as $option) : ?>
                    <option value="<?= (int)$option['id'] ?>"><?= h($option['name']) ?>（<?= h($option['code']) ?>）</option>
                <?php endforeach; ?>
                </select>
            </label>
            <button class="btn btn-outline-secondary">入力欄に複製</button>
        </form>
        </details>
    <?php endif; ?>
    <?php if ($kind === 'materials' && $showEditor) : ?>
    <div class="d-flex gap-3 align-items-center mb-4">
        <?php if ($previewImage !== null) : ?>
            <img src="/admin/catalog/images/<?= rawurlencode($previewImage['code']) ?>" alt="<?= h($previewImage['alt_text']) ?>"
                class="ui-material-image">
        <?php else : ?>
            <span class="ui-material-image" aria-label="代替画像">教材</span>
        <?php endif; ?>
        <span><?= $previewImage ? '教材画像コード · ' . h($previewImage['code'])
            : (!empty($record['image_asset_id']) && empty($fields['clear_legacy_image']) ? '従来の画像を参照中' : '教材画像は任意です。') ?></span>
    </div>
    <?php endif; ?>
    <?php if ($state['links']) : ?>
    <section class="mb-4">
        <h2 class="h4">登録済みの販売先</h2>
        <?php foreach ($state['links'] as $link) : ?>
            <p class="text-break">#<?= (int)$link['id'] ?> · <?= h($link['provider']) ?> ·
                <?= $this->element('admin_status', ['status' => $link['status']]) ?> · <?= h($link['affiliate_url']) ?></p>
            <?php if (!$draft && !$submitted && $state['edition'] && $link['status'] !== 'SUSPENDED') : ?>
                <?= $stopForm('この販売先を停止', (int)$link['id']) ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <?php if ($exam !== null) : ?>
    <details class="admin-action mb-4"<?= $showEditor ? ' open' : '' ?>>
        <summary><?= $draft ? '下書きを編集' : ($kind === 'metrics' || $code !== null ? '編集' : '新規作成') ?></summary>
    <?php endif; ?>
    <section class="card p-3 p-md-4 mb-4">
        <h2 class="h4"><?= $draft ? '下書きを編集' : '入力内容' ?></h2>
        <p>保存した変更は承認待ちの下書きになります。
            <?php if ($draft) : ?>
                <a href="/admin/catalog/drafts/<?= (int)$draft['id'] ?>">この明細の確認・承認へ</a>
            <?php endif; ?>
        </p>
        <?= $this->Form->create(null, ['url' => $path, 'autocomplete' => 'off', 'id' => 'catalog-editor']) ?>
        <?= $this->Form->hidden('request_id', ['value' => $requestId]) ?>
        <?= $this->Form->hidden('revision', ['value' => $revision]) ?>
        <?= $this->Form->hidden('draft', ['value' => $draft['id'] ?? 0]) ?>
        <?= $this->Form->hidden('copy', ['value' => $source['id'] ?? 0]) ?>
        <?php if ($codeKind) : ?>
            <label class="d-block mb-3"><?= $kind === 'schedule' ? '開催回コード' : '教材コード' ?>
                <input class="form-control" name="code" value="<?= h($code) ?>"
                    <?= $code !== null ? 'readonly' : '' ?> required maxlength="64">
            </label>
        <?php endif; ?>
        <?php if ($source) : ?>
        <?= $this->Form->hidden('source_hash', ['value' => $source['hash']]) ?>
        <p>複製元 · <?= h($source['name']) ?>（<?= h($source['code']) ?>）</p>
        <label class="d-block mb-3"><input class="form-check-input" type="checkbox" name="copy_confirmed"
            value="1" <?= $confirmed ? 'checked' : '' ?> required> 適用先でも各項目の値・出典・条件が妥当であることを確認した</label>
        <?php endif; ?>
        <?= $this->element('catalog_presentation_fields', compact('kind', 'fields', 'offer', 'state')) ?>
        <?php if ($groupEditions) : ?>
        <fieldset class="mt-3">
            <legend class="h5">同じ明細で承認する他の試験版</legend>
            <?php foreach ($groupEditions as $id => $edition) : ?>
                <div class="row g-3 mb-3">
                    <p class="col-12 mb-0"><?= h($edition['name']) ?>（<?= h($edition['code']) ?>）</p>
                    <div class="col-md-4">
                        <?= $this->Form->control("material_group.editions.$id.sort_order", ['type' => 'number', 'min' => 0,
                            'max' => 4294967295, 'label' => '表示順', 'class' => 'form-control', 'value' => $edition['sort_order']]) ?>
                    </div>
                    <div class="col-md-8">
                        <?= $this->Form->control("material_group.editions.$id.learning_purpose", ['label' => '学習目的',
                            'maxlength' => 255, 'class' => 'form-control', 'value' => $edition['learning_purpose'] ?? '']) ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>
        <?php foreach ($groupOffers as $index => $groupOffer) : ?>
            <details class="admin-action mt-2">
                <summary class="text-break">同じ明細の販売先 <?= h($groupOffer['provider']) ?> · <?= (int)$index + 1 ?></summary>
                <?= $this->element('catalog_offer_fields', ['prefix' => "material_group.offers.$index", 'offer' => $groupOffer]) ?>
                <label class="d-block mt-2">
                    <input class="form-check-input" type="checkbox" name="material_group[offers][<?= (int)$index ?>][remove]"
                        value="1" <?= ($groupOffer['remove'] ?? null) === '1' ? 'checked' : '' ?>>
                    この販売先の変更を下書きから取り除く
                </label>
            </details>
        <?php endforeach; ?>
        <?php if ($submitted) : ?>
            <?= $this->Form->hidden('plan_hash', ['value' => $plan['planHash']]) ?>
            <section class="border-top pt-3 mt-4" aria-labelledby="catalog-diff">
                <h3 class="h5" id="catalog-diff">変更差分</h3>
                <?php if ($plan['classification'] === 'UNCHANGED') : ?><p>変更はありません。</p><?php endif; ?>
                <?= $this->element('catalog_plan', compact('plan')) ?>
            </section>
            <?= $authFields() ?>
            <button class="btn btn-primary mt-3" name="operation" value="save">下書きを保存</button>
        <?php endif; ?>
        <button class="btn <?= $submitted ? 'btn-outline-primary' : 'btn-primary' ?> mt-3"
            name="operation" value="preview" formnovalidate>変更差分を確認</button>
        <?= $this->Form->end() ?>
    </section>
    <?php if ($exam !== null) : ?></details><?php endif; ?>
<?php endif; ?>
