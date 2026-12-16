(() => {
    const preview = document.querySelector('[data-category-icon-preview]');
    const label = document.querySelector('[data-category-icon-preview-label]');
    document.querySelector('.category-icon-options').addEventListener('change', (event) => {
        const option = event.target.closest('label');
        preview.replaceChildren(option.querySelector('svg').cloneNode(true));
        label.textContent = `選択中のアイコン「${option.querySelector('span').textContent}」`;
    });
})();
