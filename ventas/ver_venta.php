<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$idFuncionarioSesion = filter_var(
    $_SESSION['id_funcionario'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$rolSesion = is_string($_SESSION['rol'] ?? null) ? strtolower(trim($_SESSION['rol'])) : null;
if (
    $idFuncionarioSesion === false
    || $idFuncionarioSesion === null
    || !is_string($rolSesion)
    || !in_array($rolSesion, ['administrador', 'vendedor'], true)
) {
    session_unset();
    session_destroy();
    header('Location: ../login.php');
    exit;
}
$idFuncionarioSesion = (int) $idFuncionarioSesion;
$rolSesion = (string) $rolSesion;

require_once '../funciones/validaciones.php';
require_once '../funciones/conexion.php';
require_once '../funciones/autorizacion_ventas.php';

function escapar(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function mostrarError(int $codigo, string $mensaje): void
{
    http_response_code($codigo);
    exit($mensaje);
}

$idVenta = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($idVenta === false || $idVenta === null) {
    mostrarError(400, 'Debe proporcionar un ID de venta válido.');
}

try {
    $pdo = conectar();
    if (!funcionarioTieneAccesoVentas($pdo, $idFuncionarioSesion, $rolSesion)) {
        session_unset();
        session_destroy();
        header('Location: ../login.php');
        exit;
    }

    $stmtVenta = $pdo->prepare(
        'SELECT v.id_ventas, v.total_venta, v.fecha_hora, v.id_funcionario,
                c.rut, c.nombre AS cliente_nombre, c.apellidos AS cliente_apellidos,
                m.nombre_medio,
                COALESCE(NULLIF(CONCAT_WS(\' \', f.nombre, f.apellido), \'\'), \'No disponible\') AS vendedor
         FROM Ventas v
         LEFT JOIN Clientes c ON v.id_cliente = c.id_cliente
         LEFT JOIN Medio_pago m ON v.id_medio_pago = m.id_medio_pago
         LEFT JOIN funcionarios f ON v.id_funcionario = f.id_funcionario
         WHERE v.id_ventas = :id'
    );
    $stmtVenta->execute([':id' => $idVenta]);
    $venta = $stmtVenta->fetch(PDO::FETCH_ASSOC);
    if (!$venta) {
        mostrarError(404, 'La venta solicitada no existe.');
    }

    $stmtDetalle = $pdo->prepare(
        'SELECT p.nombre AS producto_nombre, d.precio_unitario,
                SUM(d.cantidad) AS cantidad, SUM(d.subtotal) AS subtotal
         FROM Detalle_Ventas d
         INNER JOIN Productos p ON d.id_producto = p.id_producto
         WHERE d.id_ventas = :id
         GROUP BY d.id_producto, p.nombre, d.precio_unitario
         ORDER BY p.nombre'
    );
    $stmtDetalle->execute([':id' => $idVenta]);
    $detalles = $stmtDetalle->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Error al consultar boleta de venta: ' . $e->getMessage());
    mostrarError(500, 'No fue posible cargar la boleta. Intente nuevamente.');
}

$rutCliente = is_string($venta['rut'] ?? null) && validarRut($venta['rut'])
    ? $venta['rut']
    : 'No disponible (RUT inválido)';
$fechaHora = DateTime::createFromFormat(
    '!Y-m-d H:i:s',
    (string) $venta['fecha_hora'],
    new DateTimeZone('UTC')
);
if ($fechaHora !== false) {
    $fechaHora->setTimezone(new DateTimeZone('America/Santiago'));
}
$fechaHoraMostrar = $fechaHora ? $fechaHora->format('d/m/Y H:i:s') : (string) $venta['fecha_hora'];
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Boleta N° <?= escapar((string) $venta['id_ventas']) ?></title>
    <link rel="stylesheet" href="../css/boleta.css">
</head>
<body>

<div class="boleta-container">
    <main class="boleta-card">
        <header class="boleta-header">
            <div class="brand-copy">
                <h1 class="brand-title">MarketPlus <span>· Comprobante de Venta Electrónico</span></h1>
                <p class="brand-note">Comprobante de compra</p>
            </div>
            <div class="header-meta">
                <div class="folio-badge">
                    <span class="label">Folio de venta</span>
                    <span class="number">#<?= escapar(str_pad((string) $venta['id_ventas'], 6, '0', STR_PAD_LEFT)) ?></span>
                </div>
                <span class="stamp-paid"><span class="status-indicator" aria-hidden="true"></span>PAGADO</span>
            </div>
        </header>

        <div class="boleta-content">
            <section class="info-section" aria-label="Información de la venta y del cliente">
                <div class="info-block">
                    <h2 class="info-block-title">Datos de la operación</h2>
                    <div class="info-row">
                        <span class="info-label">Fecha y hora</span>
                        <span class="info-value"><?= escapar($fechaHoraMostrar) ?></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Medio de pago</span>
                        <span class="info-value"><?= escapar((string) ($venta['nombre_medio'] ?? 'No disponible')) ?></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Vendedor</span>
                        <span class="info-value"><?= escapar((string) $venta['vendedor']) ?></span>
                    </div>
                </div>
                <div class="info-block">
                    <h2 class="info-block-title">Datos del cliente</h2>
                    <div class="info-row">
                        <span class="info-label">RUT</span>
                        <span class="info-value"><?= escapar($rutCliente) ?></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">Cliente</span>
                        <span class="info-value"><?= escapar(trim(($venta['cliente_nombre'] ?? '') . ' ' . ($venta['cliente_apellidos'] ?? '')) ?: 'No disponible') ?></span>
                    </div>
                </div>
            </section>

            <section class="receipt-section" aria-labelledby="productos-title">
                <h2 class="section-title" id="productos-title">Detalle de productos</h2>
                <div class="table-responsive">
                    <table class="tabla-productos">
                        <thead>
                            <tr>
                                <th scope="col">Producto</th>
                                <th scope="col" class="text-center">Cant.</th>
                                <th scope="col" class="text-right">Precio U.</th>
                                <th scope="col" class="text-right">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($detalles === []): ?>
                                <tr><td colspan="4" class="empty-state">Esta venta no tiene productos registrados.</td></tr>
                            <?php else: ?>
                                <?php foreach ($detalles as $item): ?>
                                <tr>
                                    <td><?= escapar((string) $item['producto_nombre']) ?></td>
                                    <td class="text-center"><?= escapar((string) $item['cantidad']) ?></td>
                                    <td class="text-right">$<?= number_format((float) $item['precio_unitario'], 0, ',', '.') ?></td>
                                    <td class="text-right">$<?= number_format((float) $item['subtotal'], 0, ',', '.') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="summary-container">
                <div class="summary-box">
                    <span class="label">Total Pagado</span>
                    <span class="amount">$<?= number_format((float) $venta['total_venta'], 0, ',', '.') ?> CLP</span>
                </div>
            </div>

            <footer class="footer-note">
                <p>¡Gracias por su compra en MarketPlus!</p>
            </footer>
        </div>
    </main>

    <nav class="actions" aria-label="Acciones del comprobante">
        <a href="registrar_venta.php" class="btn btn-back">← Nueva Venta</a>
        <button
            type="button"
            id="descargar-pdf"
            class="btn btn-print"
            data-folio="<?= escapar(str_pad((string) $venta['id_ventas'], 6, '0', STR_PAD_LEFT)) ?>"
        >Descargar PDF</button>
    </nav>
    <p class="download-status" id="pdf-status" role="status" aria-live="polite"></p>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
    const botonDescargarPDF = document.getElementById('descargar-pdf');
    const estadoDescargaPDF = document.getElementById('pdf-status');

    botonDescargarPDF.addEventListener('click', async () => {
        if (typeof window.html2pdf !== 'function') {
            estadoDescargaPDF.dataset.state = 'error';
            estadoDescargaPDF.textContent = 'No se pudo cargar el generador de PDF. Recargue la página e intente nuevamente.';
            return;
        }

        botonDescargarPDF.disabled = true;
        botonDescargarPDF.setAttribute('aria-busy', 'true');
        estadoDescargaPDF.dataset.state = '';
        estadoDescargaPDF.textContent = 'Generando el PDF...';

        const folio = botonDescargarPDF.dataset.folio.replace(/[^a-zA-Z0-9_-]/g, '_');
        const comprobante = document.querySelector('.boleta-card');
        const dimensionesComprobante = comprobante.getBoundingClientRect();
        const anchoComprobante = Math.max(1, dimensionesComprobante.width);
        const altoComprobante = Math.max(dimensionesComprobante.height, comprobante.scrollHeight, 1);
        const altoVentanaCaptura = Math.max(
            window.innerHeight,
            document.documentElement.scrollHeight,
            altoComprobante
        );
        const anchoPaginaMM = 210;
        const margenPaginaMM = 10;
        const anchoContenidoMM = anchoPaginaMM - margenPaginaMM * 2;
        const altoPaginaMM = Math.max(
            297,
            Math.ceil((altoComprobante / anchoComprobante) * anchoContenidoMM + margenPaginaMM * 2)
        );
        const opcionesPDF = {
            margin: margenPaginaMM,
            filename: `Boleta_MarketPlus_${folio}.pdf`,
            image: { type: 'jpeg', quality: 0.98 },
            html2canvas: {
                scale: 2,
                logging: false,
                useCORS: true,
                backgroundColor: '#ffffff',
                height: altoComprobante,
                windowHeight: altoVentanaCaptura,
                scrollY: 0,
                onclone: (documentoClonado) => {
                    const comprobanteClonado = documentoClonado.querySelector('.boleta-card');
                    const contenedorTabla = comprobanteClonado.querySelector('.table-responsive');
                    const tabla = contenedorTabla.querySelector('.tabla-productos');
                    const cuerpoTabla = tabla.querySelector('tbody');

                    comprobanteClonado.style.height = 'auto';
                    comprobanteClonado.style.maxHeight = 'none';
                    comprobanteClonado.style.overflow = 'visible';
                    comprobanteClonado.style.margin = '0';
                    contenedorTabla.style.overflow = 'visible';
                    contenedorTabla.style.height = 'auto';
                    contenedorTabla.style.maxHeight = 'none';
                    tabla.style.width = '100%';
                    tabla.style.minWidth = '0';
                    cuerpoTabla.style.display = 'table-row-group';
                    cuerpoTabla.querySelectorAll('tr').forEach((fila) => {
                        fila.style.display = 'table-row';
                        fila.style.visibility = 'visible';
                        fila.style.breakInside = 'avoid';
                        fila.style.pageBreakInside = 'avoid';
                    });
                }
            },
            jsPDF: {
                unit: 'mm',
                format: [anchoPaginaMM, altoPaginaMM],
                orientation: 'portrait'
            }
        };

        try {
            await window.html2pdf()
                .set(opcionesPDF)
                .from(comprobante)
                .save();
            estadoDescargaPDF.dataset.state = 'success';
            estadoDescargaPDF.textContent = 'PDF descargado correctamente.';
        } catch (error) {
            console.error('Error al generar el PDF de la boleta:', error);
            estadoDescargaPDF.dataset.state = 'error';
            estadoDescargaPDF.textContent = 'No se pudo generar el PDF. Intente nuevamente.';
        } finally {
            botonDescargarPDF.disabled = false;
            botonDescargarPDF.removeAttribute('aria-busy');
        }
    });
</script>

</body>
</html>
