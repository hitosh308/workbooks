'use strict';

for (const statusFilter of document.querySelectorAll('[data-admin-status-filter]')) {
    const statusOptions = Array.from(statusFilter.querySelectorAll('input[type="checkbox"]'));
    const statusSummary = statusFilter.querySelector('[data-status-summary]');

    function showStatusSelection() {
        const count = statusOptions.filter((option) => option.checked).length;
        statusSummary.textContent = count === 0 || count === statusOptions.length ? 'すべて' : `${count}件選択`;
    }

    function selectStatuses(checked) {
        for (const option of statusOptions) {
            option.checked = checked;
        }
        showStatusSelection();
    }

    statusFilter.querySelector('[data-status-actions]').hidden = false;
    statusFilter.querySelector('[data-status-all]').addEventListener('click', () => selectStatuses(true));
    statusFilter.querySelector('[data-status-clear]').addEventListener('click', () => selectStatuses(false));
    statusFilter.addEventListener('change', showStatusSelection);
    window.addEventListener('pageshow', showStatusSelection);
}
