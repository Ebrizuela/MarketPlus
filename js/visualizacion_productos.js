document.addEventListener('DOMContentLoaded', () => {
    const searchInput = document.getElementById('searchInput');
    const table = document.getElementById('tablaProductos');
    if (!searchInput || !table) return;

    const rows = table.querySelectorAll('tbody tr');
    const normalize = value => value
        .toLocaleLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim();

    table.addEventListener('error', event => {
        const image = event.target;
        if (!(image instanceof HTMLImageElement) || !image.classList.contains('product-image')) return;

        image.hidden = true;
        const fallback = image.nextElementSibling;
        if (fallback instanceof HTMLElement && fallback.classList.contains('image-fallback')) {
            fallback.hidden = false;
        }
    }, true);

    searchInput.addEventListener('input', () => {
        const term = normalize(searchInput.value);

        rows.forEach(row => {
            if (row.querySelector('.empty-state')) return;

            const searchableFields = normalize(row.dataset.search || '');
            row.hidden = !searchableFields.includes(term);
        });
    });
});