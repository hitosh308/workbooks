<?php
$url = $dashboardUrl($selection + ['tab' => 'bookmarks'], $bookmarkPage);
$bookmarkUrl = static fn(int $page): string => $dashboardUrl(
    $selection + ['tab' => 'bookmarks'],
    $page,
    'learning-bookmarks',
);
?>
<section class="my-learning-section dashboard-panel" aria-labelledby="learning-bookmarks"
         data-mypage-bookmarks="<?= h($url) ?>">
    <h2 class="h4" id="learning-bookmarks" tabindex="-1">ブックマーク一覧</h2>
    <div class="my-learning-bookmark-content" data-bookmark-content>
        <p class="small text-body-secondary">登録総数 <?= h(number_format($learning['bookmarked'] ?? 0)) ?>件</p>
        <?php if (!$bookmarks['items']) : ?>
            <p class="mb-0">ブックマークした問題はありません。</p>
        <?php else : ?>
            <table class="table my-learning-bookmarks align-top" role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">資格名</th>
                        <th scope="col" role="columnheader">問題</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    <?php foreach ($bookmarks['items'] as $item) : ?>
                        <tr role="row">
                            <td role="cell"><?= h($item['certification']) ?></td>
                            <td role="cell">
                                <div class="my-learning-bookmark-row">
                                    <?php if ($item['prompt'] === null) : ?>
                                        <p class="mb-0 text-body-secondary">公開停止・利用不可</p>
                                    <?php else : ?>
                                        <p class="mb-0"><?= $this->Html->link(
                                            $item['prompt'],
                                            '/questions/' . rawurlencode($item['code']),
                                        ) ?></p>
                                    <?php endif; ?>
                                    <?php
                                    $target = rawurlencode($item['code']);
                                    $fields = $selection + [
                                        'actor' => $actor, 'return_to' => 'mypage', 'enabled' => 0,
                                        'bookmark_page' => $bookmarkPage,
                                    ];
                                    $fields += $operationFields('remove', $fields, $item['code'], $item['bookmark_base']);
                                    ?>
                                    <details class="my-learning-bookmark-remove">
                                        <summary aria-label="ブックマーク解除" title="ブックマーク解除">
                                            <svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" width="20" height="20"
                                                 fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"
                                                 stroke-linejoin="round">
                                                <path d="M6 4h12v16l-6-3.5L6 20z M9 10h6"/>
                                            </svg>
                                        </summary>
                                        <?= $this->Form->create(null, [
                                            'url' => '/learning-bookmarks/' . $target,
                                            'class' => 'my-learning-bookmark-confirm',
                                            'role' => 'dialog',
                                            'aria-label' => 'ブックマークを解除しますか？',
                                            'data-bookmark-url' => $this->Url->build('/api/v1/bookmarks/' . $target),
                                        ]) ?>
                                        <?= $this->element('ui/practice_fields', ['fields' => $fields]) ?>
                                        <p class="mb-2">ブックマークを解除しますか？</p>
                                        <div class="my-learning-bookmark-confirm-actions">
                                            <?= $this->Html->link('キャンセル', $bookmarkUrl($bookmarkPage), [
                                                'class' => 'btn btn-sm btn-outline-secondary',
                                                'data-bookmark-cancel' => true,
                                            ]) ?>
                                            <?= $this->Form->button('解除する', ['class' => 'btn btn-sm btn-primary']) ?>
                                        </div>
                                        <?= $this->Form->end() ?>
                                    </details>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?= $this->element('ui/pagination', [
                'page' => $bookmarkPage, 'totalPages' => $bookmarks['pages'],
                'label' => 'ブックマーク一覧のページ',
                'previousUrl' => $bookmarkUrl($bookmarkPage - 1),
                'nextUrl' => $bookmarkUrl($bookmarkPage + 1),
            ]) ?>
        <?php endif; ?>
    </div>
    <div class="my-learning-bookmark-feedback">
        <p data-bookmark-status role="status"></p>
        <button type="button" class="btn btn-outline-primary btn-sm" data-bookmark-retry hidden>再試行</button>
    </div>
</section>
