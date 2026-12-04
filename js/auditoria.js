(() => {
    'use strict';

    const script = document.currentScript;
    const apiPath = script ? script.getAttribute('data-api') : null;
    const apiUrl = new URL(apiPath || '../funciones/api_auditoria.php', window.location.href);
    const filterForm = document.getElementById('audit-filters');
    const eventsBody = document.getElementById('events-body');
    const totalEvents = document.getElementById('total-events');
    const resultsSummary = document.getElementById('results-summary');
    const pageStatus = document.getElementById('page-status');
    const previousPage = document.getElementById('previous-page');
    const nextPage = document.getElementById('next-page');
    const modal = document.getElementById('event-modal');
    const modalTitle = document.getElementById('modal-title');
    const modalMetadata = document.getElementById('modal-metadata');
    const modalDescription = document.getElementById('modal-description');
    const jsonBefore = document.getElementById('json-before');
    const jsonAfter = document.getElementById('json-after');
    const closeModal = document.getElementById('close-modal');

    if (!filterForm || !eventsBody || !totalEvents || !resultsSummary || !pageStatus
        || !previousPage || !nextPage || !modal || !modalTitle || !modalMetadata
        || !modalDescription || !jsonBefore || !jsonAfter || !closeModal) {
        console.error('No se pudo inicializar la interfaz de auditoría: faltan elementos requeridos.');
        return;
    }

    const perPage = 20;
    let currentPage = 1;
    let listRequest = 0;
    let detailRequest = 0;

    function text(value, fallback = '—') {
        return value === null || value === undefined || value === '' ? fallback : String(value);
    }

    function formatDate(value) {
        if (!value) {
            return '—';
        }

        const parsed = new Date(String(value));
        if (Number.isNaN(parsed.getTime())) {
            return String(value);
        }

        return new Intl.DateTimeFormat('es', {
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            timeZone: 'America/Santiago'
        }).format(parsed);
    }

    function moduleClass(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9_-]/g, '');
    }

    function formatJson(value) {
        if (typeof value === 'string') {
            try {
                return JSON.stringify(JSON.parse(value), null, 2);
            } catch (error) {
                return value;
            }
        }

        return JSON.stringify(value === undefined ? null : value, null, 2);
    }

    async function requestJson(url) {
        const response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        });

        let payload;
        try {
            payload = await response.json();
        } catch (error) {
            throw new Error('El servidor devolvió una respuesta inválida.');
        }

        if (!response.ok) {
            throw new Error(payload && typeof payload.error === 'string'
                ? payload.error
                : 'No fue posible consultar la auditoría.');
        }

        return payload;
    }

    function showTableMessage(message) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.className = 'table-message';
        cell.colSpan = 7;
        cell.textContent = message;
        row.appendChild(cell);
        eventsBody.replaceChildren(row);
    }

    function appendCell(row, value, className) {
        const cell = document.createElement('td');
        if (className) {
            cell.className = className;
        }
        cell.textContent = value;
        row.appendChild(cell);
        return cell;
    }

    function renderEvents(events) {
        eventsBody.replaceChildren();
        if (events.length === 0) {
            showTableMessage('No se encontraron eventos para los filtros seleccionados.');
            return;
        }

        const fragment = document.createDocumentFragment();
        events.forEach((event) => {
            const row = document.createElement('tr');
            appendCell(row, formatDate(event.fecha_evento));

            const moduleCell = document.createElement('td');
            const badge = document.createElement('span');
            badge.className = `badge badge-${moduleClass(event.modulo)}`;
            badge.textContent = text(event.modulo);
            moduleCell.appendChild(badge);
            row.appendChild(moduleCell);

            appendCell(row, text(event.tipo_evento), 'event-type');
            appendCell(row, text(event.descripcion));
            appendCell(row, text(event.nombre_usuario));
            appendCell(row, text(event.id_registro_afectado));

            const actionCell = document.createElement('td');
            const button = document.createElement('button');
            button.className = 'view-detail';
            button.type = 'button';
            button.dataset.eventId = String(event.id_evento);
            button.textContent = 'Ver detalle';
            actionCell.appendChild(button);
            row.appendChild(actionCell);
            fragment.appendChild(row);
        });
        eventsBody.appendChild(fragment);
    }

    function renderPagination(pagination) {
        currentPage = Number(pagination.pagina) || 1;
        const total = Number(pagination.total) || 0;
        const totalPages = Math.max(1, Number(pagination.total_paginas) || 1);
        const pageSize = Number(pagination.por_pagina) || perPage;
        const firstResult = total === 0 ? 0 : ((currentPage - 1) * pageSize) + 1;
        const lastResult = Math.min(currentPage * pageSize, total);

        totalEvents.textContent = String(total);
        resultsSummary.textContent = `Mostrando ${firstResult}–${lastResult} de ${total} eventos`;
        pageStatus.textContent = `Página ${currentPage} de ${totalPages}`;
        previousPage.disabled = currentPage <= 1;
        nextPage.disabled = currentPage >= totalPages;
    }

    async function loadEvents() {
        const requestId = ++listRequest;
        const params = new URLSearchParams(new FormData(filterForm));
        params.set('page', String(currentPage));
        params.set('per_page', String(perPage));
        const url = new URL(apiUrl.href);
        url.search = params.toString();
        resultsSummary.textContent = 'Cargando eventos…';
        showTableMessage('Cargando eventos…');
        previousPage.disabled = true;
        nextPage.disabled = true;

        try {
            const payload = await requestJson(url.href);
            if (requestId !== listRequest) {
                return;
            }
            if (!Array.isArray(payload.eventos) || !payload.paginacion) {
                throw new Error('La respuesta de auditoría no tiene el formato esperado.');
            }
            renderEvents(payload.eventos);
            renderPagination(payload.paginacion);
        } catch (error) {
            if (requestId !== listRequest) {
                return;
            }
            showTableMessage(error.message || 'No fue posible cargar los eventos.');
            totalEvents.textContent = '—';
            resultsSummary.textContent = error.message || 'No fue posible cargar los eventos.';
            pageStatus.textContent = `Página ${currentPage}`;
        }
    }

    function renderMetadata(event) {
        const items = [
            ['Módulo', event.modulo],
            ['Tipo de evento', event.tipo_evento],
            ['Fecha y hora', formatDate(event.fecha_evento)],
            ['Usuario', event.nombre_usuario],
            ['ID de usuario', event.id_usuario_responsable],
            ['ID de registro', event.id_registro_afectado],
            ['IP de origen', event.ip_origen],
            ['ID de evento', event.id_evento]
        ];
        const fragment = document.createDocumentFragment();

        items.forEach(([label, value]) => {
            const item = document.createElement('div');
            item.className = 'metadata-item';
            const caption = document.createElement('span');
            caption.textContent = label;
            const content = document.createElement('strong');
            content.textContent = text(value);
            item.append(caption, content);
            fragment.appendChild(item);
        });
        modalMetadata.replaceChildren(fragment);
    }

    async function openEventDetail(eventId) {
        const requestId = ++detailRequest;
        modalTitle.textContent = `Evento #${eventId}`;
        modalMetadata.replaceChildren();
        modalDescription.textContent = 'Cargando detalle…';
        jsonBefore.textContent = '{}';
        jsonAfter.textContent = '{}';
        if (!modal.open) {
            modal.showModal();
        }

        const url = new URL(apiUrl.href);
        url.search = new URLSearchParams({ id: eventId }).toString();
        try {
            const payload = await requestJson(url.href);
            if (requestId !== detailRequest) {
                return;
            }
            if (!payload.evento || typeof payload.evento !== 'object') {
                throw new Error('El servidor no devolvió el detalle del evento.');
            }
            const event = payload.evento;
            modalTitle.textContent = `Evento #${text(event.id_evento, eventId)}`;
            renderMetadata(event);
            modalDescription.textContent = text(event.descripcion, '');
            jsonBefore.textContent = formatJson(event.datos_previos);
            jsonAfter.textContent = formatJson(event.datos_nuevos);
        } catch (error) {
            if (requestId === detailRequest) {
                modalDescription.textContent = error.message || 'No fue posible cargar el detalle.';
            }
        }
    }

    filterForm.addEventListener('submit', (event) => {
        event.preventDefault();
        currentPage = 1;
        loadEvents();
    });

    filterForm.addEventListener('reset', () => {
        window.setTimeout(() => {
            currentPage = 1;
            loadEvents();
        }, 0);
    });

    previousPage.addEventListener('click', () => {
        if (currentPage > 1) {
            currentPage -= 1;
            loadEvents();
        }
    });

    nextPage.addEventListener('click', () => {
        currentPage += 1;
        loadEvents();
    });

    eventsBody.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-event-id]');
        if (button && eventsBody.contains(button)) {
            openEventDetail(button.dataset.eventId);
        }
    });

    closeModal.addEventListener('click', () => modal.close());
    loadEvents();
})();
