document.addEventListener('DOMContentLoaded', () => {
    const searchInput = document.getElementById('searchInput');
    const stateFilter = document.getElementById('estadoFilter');
    const table = document.getElementById('tablaProductos');
    const exportLink = document.getElementById('exportarReporte');

    if (!table || !searchInput || !stateFilter || !exportLink) {
        return;
    }

    const rows = Array.from(table.querySelectorAll('tbody tr[data-estado]'));
    const noResults = document.getElementById('noResults');

    const applyFilters = () => {
        const term = searchInput.value.trim().toLocaleLowerCase();
        const selectedState = stateFilter.value;
        let visibleCount = 0;

        rows.forEach(row => {
            const matchesSearch = row.dataset.search.toLocaleLowerCase().includes(term);
            const matchesState = selectedState === 'todos' || row.dataset.estado === selectedState;
            const visible = matchesSearch && matchesState;

            row.hidden = !visible;
            if (visible) visibleCount += 1;
        });

        if (noResults) noResults.hidden = visibleCount > 0 || rows.length === 0;

        const params = new URLSearchParams();
        params.set('estado', selectedState);
        params.set('busqueda', searchInput.value.trim());
        exportLink.href = `exportar_reporte.php?${params.toString()}`;
    };

    searchInput.addEventListener('input', applyFilters);
    stateFilter.addEventListener('change', applyFilters);
    applyFilters();
});
