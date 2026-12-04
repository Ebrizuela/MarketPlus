let listaProductos = [];
let detalleVenta = [];
let controladorBusqueda = null;
let rutVerificado = false;
let rutVerificacionPendiente = false;
let rutBuscado = '';
let versionBusquedaRut = 0;

const formatoMoneda = new Intl.NumberFormat('es-CL', {
    maximumFractionDigits: 0
});

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('rut_cliente').addEventListener('input', manejarEntradaRut);
    document.getElementById('rut_cliente').addEventListener('blur', manejarSalidaRut);
    document.getElementById('rut_cliente').addEventListener('keydown', manejarTeclaRut);
    document.getElementById('nombre_cliente').addEventListener('input', actualizarEstadoBotonGuardar);
    document.getElementById('verificar_cliente').addEventListener('click', validarYBuscarCliente);
    document.getElementById('crear_cliente').addEventListener('click', crearCliente);
    document.getElementById('agregar_producto').addEventListener('click', agregarProducto);
    document.getElementById('finalizar_venta').addEventListener('click', finalizarVenta);
    document.getElementById('select_producto').addEventListener('change', actualizarLimiteCantidad);
    document.getElementById('tabla_detalle').addEventListener('input', actualizarDetalleEnEdicion);
    document.getElementById('tabla_detalle').addEventListener('change', actualizarCantidad);
    document.getElementById('tabla_detalle').addEventListener('click', manejarAccionDetalle);
    document.getElementById('id_medio_pago').addEventListener('change', actualizarEstadoBotonGuardar);

    actualizarEstadoBotonGuardar();
    cargarProductos();
});

function mostrarToast(mensaje, tipo = 'info', duracion = 4500) {
    const contenedor = document.getElementById('toast-container');
    const toast = document.createElement('div');
    toast.className = `toast toast-${tipo}`;
    toast.setAttribute('role', tipo === 'error' ? 'alert' : 'status');
    toast.textContent = mensaje;
    contenedor.appendChild(toast);
    window.setTimeout(() => toast.remove(), duracion);
}

function normalizarRut(rut) {
    return rut.trim().replace(/[.-]/g, '').toUpperCase();
}

function limpiarRutParaFormato(rut) {
    return rut.replace(/[^0-9kK]/g, '').toUpperCase().slice(0, 9);
}

function agruparDigitosRut(digitos) {
    return digitos.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function formatearRut(rut) {
    const limpio = limpiarRutParaFormato(rut);
    if (limpio.length <= 7) {
        return agruparDigitosRut(limpio);
    }

    const cuerpo = limpio.slice(0, -1);
    const digitoVerificador = limpio.slice(-1);
    return `${agruparDigitosRut(cuerpo)}-${digitoVerificador}`;
}

function posicionCursorRut(rut, cantidadCaracteres) {
    if (cantidadCaracteres === 0) {
        return 0;
    }

    let encontrados = 0;
    for (let indice = 0; indice < rut.length; indice += 1) {
        if (/[0-9K]/.test(rut[indice])) {
            encontrados += 1;
            if (encontrados === cantidadCaracteres) {
                let posicion = indice + 1;
                while (posicion < rut.length && /[.-]/.test(rut[posicion])) {
                    posicion += 1;
                }
                return posicion;
            }
        }
    }

    return rut.length;
}

function formatearRutEnCampo(campo) {
    const posicionOriginal = campo.selectionStart === null
        ? campo.value.length
        : campo.selectionStart;
    const caracteresAntes = limpiarRutParaFormato(campo.value.slice(0, posicionOriginal)).length;
    const rutFormateado = formatearRut(campo.value);
    if (rutFormateado === campo.value) {
        return false;
    }

    campo.value = rutFormateado;
    campo.setSelectionRange(
        posicionCursorRut(rutFormateado, caracteresAntes),
        posicionCursorRut(rutFormateado, caracteresAntes)
    );
    return true;
}

function validarRut(rut) {
    const valor = rut.trim();
    const formatoValido = /^(?:\d{7,8}-[\dkK]|\d{1,2}(?:\.\d{3}){2}-[\dkK]|\d{7,8}[\dkK])$/.test(valor);
    if (!formatoValido) {
        return false;
    }

    const normalizado = normalizarRut(valor);
    const digitos = normalizado.slice(0, -1);
    let suma = 0;
    let multiplicador = 2;

    for (let indice = digitos.length - 1; indice >= 0; indice -= 1) {
        suma += Number(digitos[indice]) * multiplicador;
        multiplicador = multiplicador === 7 ? 2 : multiplicador + 1;
    }

    const resultado = 11 - (suma % 11);
    const digitoEsperado = resultado === 11
        ? '0'
        : (resultado === 10 ? 'K' : String(resultado));

    return normalizado.slice(-1) === digitoEsperado;
}

function manejarEntradaRut(evento) {
    formatearRutEnCampo(evento.currentTarget);
    validarRutEnCampo();
}

function manejarSalidaRut(evento) {
    if (formatearRutEnCampo(evento.currentTarget)) {
        validarRutEnCampo();
    }
    buscarClienteSiValido();
}

function manejarTeclaRut(evento) {
    if (evento.key !== 'Enter') {
        return;
    }

    evento.preventDefault();
    if (formatearRutEnCampo(evento.currentTarget)) {
        validarRutEnCampo();
    }
    validarYBuscarCliente();
}

function actualizarFeedbackRut(mensaje, tipo = '') {
    const feedback = document.getElementById('rut-feedback');
    feedback.className = `feedback-text${tipo ? ` ${tipo}` : ''}`;
    feedback.textContent = mensaje;
}

function limpiarClienteSeleccionado() {
    rutVerificado = false;
    document.getElementById('id_cliente').value = '';
    const campoNombre = document.getElementById('nombre_cliente');
    campoNombre.value = '';
    campoNombre.readOnly = true;
    campoNombre.placeholder = 'Búsqueda por RUT...';
    rutBuscado = '';
    actualizarEstadoBotonGuardar();
}

function validarRutEnCampo() {
    const rut = document.getElementById('rut_cliente').value.trim();
    if (rutVerificado || rutBuscado !== '') {
        rutVerificacionPendiente = true;
    }
    rutVerificado = false;
    versionBusquedaRut += 1;
    if (controladorBusqueda) {
        controladorBusqueda.abort();
        controladorBusqueda = null;
    }
    limpiarClienteSeleccionado();
    if (!rut) {
        actualizarFeedbackRut(
            rutVerificacionPendiente ? 'RUT modificado. Vuelva a verificarlo antes de guardar.' : '',
            rutVerificacionPendiente ? 'error' : ''
        );
        document.getElementById('formulario_nuevo_cliente').hidden = true;
        return;
    }

    const valido = validarRut(rut);
    actualizarFeedbackRut(
        rutVerificacionPendiente
            ? 'RUT modificado. Vuelva a verificarlo antes de guardar.'
            : (valido ? 'Formato y dígito verificador correctos.' : 'Formato o dígito verificador inválido.'),
        rutVerificacionPendiente ? 'error' : (valido ? 'success' : 'error')
    );
    document.getElementById('formulario_nuevo_cliente').hidden = true;
}

function buscarClienteSiValido() {
    const rut = document.getElementById('rut_cliente').value.trim();
    if (rut && validarRut(rut)) {
        buscarCliente(rut);
    }
}

function validarYBuscarCliente() {
    const rut = document.getElementById('rut_cliente').value.trim();
    if (!rut || !validarRut(rut)) {
        rutVerificado = false;
        limpiarClienteSeleccionado();
        document.getElementById('formulario_nuevo_cliente').hidden = true;
        actualizarFeedbackRut('Ingrese un RUT válido, incluido su dígito verificador.', 'error');
        return;
    }
    buscarCliente(rut);
}

async function buscarCliente(rut) {
    if (controladorBusqueda) {
        controladorBusqueda.abort();
    }
    rutVerificado = false;
    rutVerificacionPendiente = false;
    limpiarClienteSeleccionado();
    controladorBusqueda = new AbortController();
    const versionActual = ++versionBusquedaRut;
    const rutNormalizado = normalizarRut(rut);
    actualizarFeedbackRut('Buscando cliente…');

    try {
        const respuesta = await fetch(`buscar_cliente.php?rut=${encodeURIComponent(rut)}`, {
            signal: controladorBusqueda.signal,
            headers: { Accept: 'application/json' }
        });
        const data = await respuesta.json();
        if (
            versionActual !== versionBusquedaRut ||
            document.getElementById('rut_cliente').value.trim() !== rut
        ) {
            return;
        }

        if (respuesta.ok && data.status === 'success') {
            const campoNombre = document.getElementById('nombre_cliente');
            campoNombre.value = `${data.cliente.nombre} ${data.cliente.apellidos}`.trim();
            campoNombre.readOnly = true;
            campoNombre.placeholder = 'Cliente verificado';
            document.getElementById('id_cliente').value = data.cliente.id_cliente;
            rutBuscado = rutNormalizado;
            rutVerificado = true;
            document.getElementById('formulario_nuevo_cliente').hidden = true;
            actualizarFeedbackRut('RUT válido y cliente encontrado.', 'success');
            actualizarEstadoControlesProductos();
        } else if (data.status === 'not_found') {
            const campoNombre = document.getElementById('nombre_cliente');
            campoNombre.value = '';
            campoNombre.readOnly = false;
            campoNombre.placeholder = 'Ingrese el nombre del cliente';
            rutBuscado = rutNormalizado;
            rutVerificado = true;
            document.getElementById('formulario_nuevo_cliente').hidden = false;
            actualizarFeedbackRut('RUT válido; puede registrar un cliente nuevo.', 'success');
            actualizarEstadoControlesProductos();
        } else {
            limpiarClienteSeleccionado();
            document.getElementById('formulario_nuevo_cliente').hidden = true;
            actualizarFeedbackRut(data.message || 'No fue posible verificar el cliente.', 'error');
        }
        actualizarEstadoBotonGuardar();
    } catch (error) {
        if (error.name !== 'AbortError' && versionActual === versionBusquedaRut) {
            limpiarClienteSeleccionado();
            document.getElementById('formulario_nuevo_cliente').hidden = true;
            actualizarFeedbackRut('No fue posible consultar el cliente. Intente nuevamente.', 'error');
        }
    }
}

async function crearCliente() {
    const rut = document.getElementById('rut_cliente').value.trim();
    const campos = {
        nombre: document.getElementById('nombre_cliente').value.trim(),
        apellidos: document.getElementById('nuevo_apellidos').value.trim(),
        correo: document.getElementById('nuevo_correo').value.trim(),
        telefono: document.getElementById('nuevo_telefono').value.trim()
    };
    const boton = document.getElementById('crear_cliente');

    if (!rutVerificado || !validarRut(rut) || rutBuscado !== normalizarRut(rut) ||
        document.getElementById('formulario_nuevo_cliente').hidden) {
        actualizarFeedbackRut('Verifique un RUT válido antes de crear el cliente.', 'error');
        return;
    }
    if (Object.values(campos).some((valor) => !valor)) {
        mostrarToast('Complete nombre, apellidos, correo y teléfono para crear el cliente.', 'error');
        return;
    }

    boton.disabled = true;
    const campoRut = document.getElementById('rut_cliente');
    campoRut.disabled = true;
    try {
        const respuesta = await fetch('crear_cliente.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ rut, ...campos })
        });
        const data = await respuesta.json();
        if (!respuesta.ok || data.status !== 'success') {
            throw new Error(data.message || 'No fue posible crear el cliente.');
        }

        document.getElementById('id_cliente').value = data.cliente.id_cliente;
        const campoNombre = document.getElementById('nombre_cliente');
        campoNombre.value = `${data.cliente.nombre} ${data.cliente.apellidos}`.trim();
        campoNombre.readOnly = true;
        campoNombre.placeholder = 'Cliente verificado';
        rutBuscado = normalizarRut(rut);
        rutVerificado = true;
        rutVerificacionPendiente = false;
        document.getElementById('formulario_nuevo_cliente').hidden = true;
        actualizarFeedbackRut('Cliente creado y asociado correctamente.', 'success');
        mostrarToast('Cliente creado correctamente. Puede continuar con la venta.', 'success');
        actualizarEstadoBotonGuardar();
    } catch (error) {
        mostrarToast(error.message || 'Error de conexión al crear el cliente.', 'error');
    } finally {
        campoRut.disabled = false;
        boton.disabled = false;
    }
}

async function cargarProductos() {
    const select = document.getElementById('select_producto');
    try {
        const respuesta = await fetch('../productos/obtener_productos.php', {
            headers: { Accept: 'application/json' }
        });
        const data = await respuesta.json();
        if (!respuesta.ok || !Array.isArray(data)) {
            throw new Error(data.error || 'Respuesta inválida al cargar productos.');
        }

        listaProductos = data;
        select.replaceChildren(new Option('-- Seleccione un producto --', ''));
        data.forEach((producto) => {
            const opcion = new Option(
                `${producto.nombre} - $${formatoMoneda.format(Number(producto.precio))} (Stock: ${producto.stock})`,
                producto.id_producto
            );
            opcion.dataset.stock = String(producto.stock);
            select.add(opcion);
        });
        actualizarLimiteCantidad();
        actualizarEstadoBotonGuardar();
    } catch (error) {
        mostrarToast('No fue posible cargar los productos. Recargue la página e intente nuevamente.', 'error');
    }
}

function actualizarLimiteCantidad() {
    const select = document.getElementById('select_producto');
    const opcion = select.options[select.selectedIndex];
    const campoCantidad = document.getElementById('cantidad_producto');
    const stock = opcion && opcion.dataset.stock !== undefined
        ? Number(opcion.dataset.stock)
        : NaN;
    campoCantidad.max = Number.isSafeInteger(stock) ? String(stock) : '';
    if (Number.isSafeInteger(stock) && Number(campoCantidad.value) > stock) {
        campoCantidad.value = String(stock);
    }
}

function agregarProducto() {
    if (!clientePuedeAgregarProductos()) {
        actualizarFeedbackRut(
            'Verifique el RUT y complete el nombre del cliente antes de agregar productos.',
            'error'
        );
        document.getElementById('rut_cliente').focus();
        return;
    }

    const select = document.getElementById('select_producto');
    const idProducto = select.value;
    const opcion = select.options[select.selectedIndex];
    const campoCantidad = document.getElementById('cantidad_producto');
    const cantidad = Number(campoCantidad.value);
    const producto = listaProductos.find((item) => String(item.id_producto) === idProducto);
    const stock = opcion && opcion.dataset.stock !== undefined
        ? Number(opcion.dataset.stock)
        : NaN;

    if (!producto || !Number.isSafeInteger(cantidad) || cantidad <= 0 ||
        !Number.isSafeInteger(stock) || stock <= 0) {
        mostrarToast('Seleccione un producto y una cantidad entera mayor que cero.', 'error');
        return;
    }
    if (cantidad > stock) {
        mostrarToast(`Stock insuficiente. Disponible: ${stock}.`, 'error');
        return;
    }

    const precio = Number(producto.precio);
    if (!Number.isFinite(precio) || precio <= 0) {
        mostrarToast('El producto tiene un precio inválido y no puede agregarse.', 'error');
        return;
    }

    const existente = detalleVenta.find((item) => String(item.id_producto) === String(idProducto));
    if (existente) {
        if (existente.cantidad + cantidad > stock) {
            mostrarToast(`La cantidad total supera el stock disponible (${stock}).`, 'error');
            return;
        }
        existente.cantidad += cantidad;
        existente.stock = stock;
    } else {
        detalleVenta.push({
            id_producto: producto.id_producto,
            nombre: producto.nombre,
            precio_unitario: precio,
            stock,
            cantidad
        });
    }

    renderizarDetalle();
}

function renderizarDetalle() {
    const tbody = document.getElementById('tabla_detalle');
    tbody.replaceChildren();

    if (detalleVenta.length === 0) {
        const fila = document.createElement('tr');
        const celda = document.createElement('td');
        celda.colSpan = 5;
        celda.className = 'tabla-empty';
        celda.textContent = 'No hay productos agregados a la venta.';
        fila.appendChild(celda);
        tbody.appendChild(fila);
        document.getElementById('total_general').textContent = '0';
        actualizarEstadoBotonGuardar();
        return;
    }

    let total = 0;
    detalleVenta.forEach((item, index) => {
        const subtotal = item.cantidad * item.precio_unitario;
        total += subtotal;
        const fila = document.createElement('tr');
        const nombre = document.createElement('td');
        nombre.textContent = item.nombre;

        const celdaCantidad = document.createElement('td');
        const campoCantidad = document.createElement('input');
        campoCantidad.type = 'number';
        campoCantidad.min = '1';
        campoCantidad.max = String(item.stock);
        campoCantidad.step = '1';
        campoCantidad.value = String(item.cantidad);
        campoCantidad.className = 'quantity-input';
        campoCantidad.dataset.index = String(index);
        campoCantidad.dataset.stock = String(item.stock);
        campoCantidad.setAttribute('aria-label', `Cantidad de ${item.nombre}`);
        celdaCantidad.appendChild(campoCantidad);

        const precio = document.createElement('td');
        precio.textContent = `$${formatoMoneda.format(item.precio_unitario)}`;
        const celdaSubtotal = document.createElement('td');
        celdaSubtotal.textContent = `$${formatoMoneda.format(subtotal)}`;

        const celdaAccion = document.createElement('td');
        celdaAccion.className = 'cell-action';
        const botonEliminar = document.createElement('button');
        botonEliminar.type = 'button';
        botonEliminar.className = 'btn btn-danger';
        botonEliminar.dataset.action = 'eliminar';
        botonEliminar.dataset.index = String(index);
        botonEliminar.textContent = 'Eliminar';
        celdaAccion.appendChild(botonEliminar);

        fila.append(nombre, celdaCantidad, precio, celdaSubtotal, celdaAccion);
        tbody.appendChild(fila);
    });

    document.getElementById('total_general').textContent = formatoMoneda.format(total);
    actualizarEstadoBotonGuardar();
}

function actualizarCantidad(evento) {
    const campo = evento.target.closest('.quantity-input');
    if (!campo) {
        return;
    }
    const indice = Number(campo.dataset.index);
    const item = detalleVenta[indice];
    const cantidad = Number(campo.value);
    const stock = Number(campo.dataset.stock);
    if (
        !item ||
        !Number.isSafeInteger(cantidad) ||
        cantidad <= 0 ||
        !Number.isSafeInteger(stock) ||
        cantidad > stock ||
        cantidad > item.stock
    ) {
        mostrarToast(`Ingrese una cantidad entre 1 y ${item ? item.stock : 0}.`, 'error');
        renderizarDetalle();
        return;
    }

    item.cantidad = cantidad;
    renderizarDetalle();
}

function actualizarDetalleEnEdicion(evento) {
    const campo = evento.target.closest('.quantity-input');
    if (!campo) {
        return;
    }

    let total = 0;
    let cantidadesValidas = true;
    const camposCantidad = Array.from(document.querySelectorAll('#tabla_detalle .quantity-input'));
    camposCantidad.forEach((campoCantidad, indice) => {
        const item = detalleVenta[indice];
        const cantidad = Number(campoCantidad.value);
        const stock = Number(campoCantidad.dataset.stock);
        const cantidadValida = item &&
            Number.isSafeInteger(cantidad) &&
            cantidad > 0 &&
            Number.isSafeInteger(stock) &&
            cantidad <= stock &&
            cantidad <= item.stock;

        if (!cantidadValida) {
            campoCantidad.setCustomValidity(`Ingrese una cantidad entre 1 y ${item ? item.stock : 0}.`);
            campoCantidad.setAttribute('aria-invalid', 'true');
            cantidadesValidas = false;
            campoCantidad.closest('tr').cells[3].textContent = '-';
            return;
        }

        campoCantidad.setCustomValidity('');
        campoCantidad.removeAttribute('aria-invalid');
        item.cantidad = cantidad;
        const subtotal = cantidad * item.precio_unitario;
        total += subtotal;
        campoCantidad.closest('tr').cells[3].textContent = `$${formatoMoneda.format(subtotal)}`;
    });

    document.getElementById('total_general').textContent = cantidadesValidas
        ? formatoMoneda.format(total)
        : '-';
    actualizarEstadoBotonGuardar();
}

function manejarAccionDetalle(evento) {
    const boton = evento.target.closest('[data-action="eliminar"]');
    if (!boton) {
        return;
    }
    detalleVenta.splice(Number(boton.dataset.index), 1);
    renderizarDetalle();
}

function clientePuedeAgregarProductos() {
    const rut = document.getElementById('rut_cliente').value.trim();
    const nombre = document.getElementById('nombre_cliente').value.trim();
    const clienteExistente = document.getElementById('id_cliente').value;
    const formularioNuevoVisible = !document.getElementById('formulario_nuevo_cliente').hidden;

    return Boolean(
        rutVerificado &&
        validarRut(rut) &&
        rutBuscado === normalizarRut(rut) &&
        nombre &&
        (clienteExistente || formularioNuevoVisible)
    );
}

function actualizarEstadoControlesProductos() {
    const puedeAgregarProductos = clientePuedeAgregarProductos();
    [
        document.getElementById('select_producto'),
        document.getElementById('cantidad_producto'),
        document.getElementById('agregar_producto')
    ].forEach((control) => {
        control.disabled = !puedeAgregarProductos;
        if (puedeAgregarProductos) {
            control.removeAttribute('disabled');
        } else {
            control.setAttribute('disabled', '');
        }
    });
    return puedeAgregarProductos;
}

function actualizarEstadoBotonGuardar() {
    const rut = document.getElementById('rut_cliente').value.trim();
    actualizarEstadoControlesProductos();

    const clienteVerificado = Boolean(
        rutVerificado &&
        document.getElementById('id_cliente').value &&
        validarRut(rut) &&
        rutBuscado === normalizarRut(rut)
    );
    const camposCantidad = Array.from(document.querySelectorAll('#tabla_detalle .quantity-input'));
    const detalleValido = detalleVenta.length > 0 &&
        camposCantidad.length === detalleVenta.length &&
        detalleVenta.every((item) =>
        Number.isSafeInteger(item.cantidad) &&
        item.cantidad > 0 &&
        Number.isSafeInteger(item.stock) &&
        item.cantidad <= item.stock &&
        Number.isFinite(item.precio_unitario) &&
        item.precio_unitario > 0
    ) &&
        camposCantidad.every((campo, indice) => {
            const cantidad = Number(campo.value);
            const stock = Number(campo.dataset.stock);
            return Number.isSafeInteger(cantidad) &&
                cantidad > 0 &&
                Number.isSafeInteger(stock) &&
                cantidad <= stock &&
                cantidad <= detalleVenta[indice].stock;
        });

    document.getElementById('finalizar_venta').disabled = !(
        clienteVerificado &&
        document.getElementById('id_medio_pago').value &&
        detalleValido
    );
}

async function finalizarVenta() {
    const rut = document.getElementById('rut_cliente').value.trim();
    const idCliente = document.getElementById('id_cliente').value;
    const idMedioPago = document.getElementById('id_medio_pago').value;
    const botonGuardar = document.getElementById('finalizar_venta');

    if (!rutVerificado || !validarRut(rut) || !idCliente || rutBuscado !== normalizarRut(rut)) {
        mostrarToast('Debe validar un RUT correcto y seleccionar el cliente correspondiente.', 'error');
        return;
    }
    if (!idMedioPago) {
        mostrarToast('Seleccione un medio de pago.', 'error');
        return;
    }
    const camposCantidad = Array.from(document.querySelectorAll('#tabla_detalle .quantity-input'));
    if (detalleVenta.length === 0 || camposCantidad.length !== detalleVenta.length || detalleVenta.some((item) =>
        !Number.isSafeInteger(item.cantidad) || item.cantidad <= 0 ||
        !Number.isSafeInteger(item.stock) || item.cantidad > item.stock ||
        !Number.isFinite(item.precio_unitario) || item.precio_unitario <= 0
    ) || camposCantidad.some((campo, indice) => {
        const cantidad = Number(campo.value);
        const stock = Number(campo.dataset.stock);
        return !Number.isSafeInteger(cantidad) ||
            cantidad < 1 ||
            !Number.isSafeInteger(stock) ||
            cantidad > stock ||
            cantidad > detalleVenta[indice].stock;
    })) {
        mostrarToast('Agregue productos con cantidad, stock y precio válidos.', 'error');
        return;
    }

    botonGuardar.disabled = true;
    try {
        const respuesta = await fetch('guardar_venta.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({
                rut,
                id_cliente: idCliente,
                id_medio_pago: idMedioPago,
                productos: detalleVenta.map(({ id_producto, cantidad }) => ({ id_producto, cantidad }))
            })
        });
        const data = await respuesta.json();
        if (!respuesta.ok || data.status !== 'success') {
            throw new Error(data.message || 'No fue posible registrar la venta.');
        }

        mostrarToast('Venta registrada correctamente. Abriendo la boleta…', 'success', 1200);
        window.setTimeout(() => {
            window.location.href = `ver_venta.php?id=${encodeURIComponent(data.id_ventas)}`;
        }, 700);
    } catch (error) {
        mostrarToast(error.message || 'Error de conexión al registrar la venta.', 'error');
        actualizarEstadoBotonGuardar();
    }
}
