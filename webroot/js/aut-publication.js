(() => {
    const form = document.getElementById('aut-approve-form');
    if (!form) return;

    const label = form.querySelector('[data-aut-select-all]');
    const selectAll = label.querySelector('input');
    const rows = Array.from(form.querySelectorAll('input[name="selected[]"]'));
    label.hidden = false;

    function updateAll() {
        const count = rows.filter(row => row.checked).length;
        selectAll.checked = count === rows.length;
        selectAll.indeterminate = count > 0 && count < rows.length;
    }

    selectAll.addEventListener('change', () => {
        rows.forEach(row => { row.checked = selectAll.checked; });
        updateAll();
    });
    rows.forEach(row => row.addEventListener('change', updateAll));
    updateAll();
})();
