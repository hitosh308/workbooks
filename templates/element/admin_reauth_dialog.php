<dialog id="admin-reauth" class="admin-reauth rounded border p-0" aria-labelledby="admin-reauth-title">
    <div class="border-bottom px-3 py-2">
        <h2 class="h5 mb-0" id="admin-reauth-title" tabindex="-1">操作の再認証</h2>
    </div>
    <div class="p-3 text-break">
        <p class="fw-semibold mb-1" data-reauth-action></p>
        <p class="mb-3" data-reauth-summary></p>
        <div data-reauth-details></div>
        <div class="mb-3" data-reauth-reason hidden></div>
        <label class="form-label" for="admin-reauth-current">現在のパスワード</label><?= $this->Ui->requiredBadge() ?>
        <input class="form-control" id="admin-reauth-current" name="current" type="password"
            autocomplete="current-password" required disabled>
    </div>
    <div class="d-flex flex-wrap justify-content-end gap-2 border-top px-3 py-2">
        <button type="button" class="btn btn-outline-secondary" data-reauth-cancel>キャンセル</button>
        <button type="submit" class="btn btn-primary" data-reauth-submit disabled></button>
    </div>
</dialog>
<noscript><p class="alert alert-warning m-3">再認証が必要な操作にはJavaScriptを有効にしてください。</p></noscript>
