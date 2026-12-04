<?php
require_once __DIR__ . '/../includes/auth.php';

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
    header('Location: ../login.php');
    exit;
}
$idFuncionarioSesion = (int) $idFuncionarioSesion;

require_once '../funciones/conexion.php';
require_once '../funciones/autorizacion_ventas.php';

$mediosPago = [];
$errorCarga = '';
$csrfToken = $_SESSION['csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['csrf_token'] = $csrfToken;
try {
    $pdo = conectar();
    if (!funcionarioTieneAccesoVentas($pdo, $idFuncionarioSesion, $rolSesion)) {
        session_unset();
        session_destroy();
        header('Location: ../login.php');
        exit;
    }

    $stmt = $pdo->query("SELECT id_medio_pago, nombre_medio FROM Medio_pago");
    $mediosPago = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('No fue posible cargar los medios de pago: ' . $e->getMessage());
    $errorCarga = 'No fue posible cargar los medios de pago. Recargue la página o contacte a soporte.';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <title>Módulo de Ventas</title>
    <link rel="stylesheet" href="../css/ventas.css?v=<?= (int) filemtime(__DIR__ . '/../css/ventas.css') ?>">
</head>
<body>

<div class="mp-page">
    <main class="mp-card-shell">
        <header class="mp-topbar">
            <div class="mp-brand">
                <span class="mp-brand-mark" aria-hidden="true">M</span>
                <span class="mp-brand-copy">
                    <strong>MarketPlus</strong>
                    <small>Módulo de ventas</small>
                </span>
            </div>

            <?php if ($rolSesion === 'administrador'): ?>
                <a class="btn-admin-home mp-back-link" href="/administrador/index.php">Volver al panel</a>
            <?php elseif ($rolSesion === 'vendedor'): ?>
                <a class="btn-admin-home mp-back-link" href="/vendedor/dashboard.php">Volver al panel</a>
            <?php else: ?>
                <span class="mp-topbar-spacer" aria-hidden="true"></span>
            <?php endif; ?>
        </header>

        <div class="mp-content">
            <h1 class="mp-page-title">Registrar una venta</h1>
            <p class="mp-page-subtitle">Agrega un cliente y los productos para completar la transacción.</p>

            <?php if ($errorCarga !== ''): ?>
                <p class="page-error" role="alert"><?= htmlspecialchars($errorCarga, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>

            <div class="mp-layout">
                <aside class="mp-left-column">
                    <section class="mp-panel mp-client-panel" aria-labelledby="cliente-title">
                        <div class="mp-panel-heading">
                            <span class="mp-panel-index">01</span>
                            <div>
                                <h2 id="cliente-title">Datos del cliente</h2>
                                <p>Verifica el RUT para continuar.</p>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="rut_cliente">RUT del Cliente</label>
                            <div class="input-inline">
                                <input type="text" id="rut_cliente" class="form-control mp-input-line" placeholder="12.345.678-K" maxlength="12" autocomplete="off" aria-describedby="rut-feedback">
                                <button class="btn btn-secondary mp-btn-soft" id="verificar_cliente" type="button">Verificar</button>
                            </div>
                            <div id="rut-feedback" class="feedback-text" role="status" aria-live="polite"></div>
                        </div>

                        <div class="form-group mp-name-group">
                            <label for="nombre_cliente">Nombre Cliente</label>
                            <input type="text" id="nombre_cliente" class="form-control mp-input-line" maxlength="45" readonly placeholder="Búsqueda por RUT..." autocomplete="given-name">
                            <input type="hidden" id="id_cliente">
                        </div>

                        <div id="formulario_nuevo_cliente" class="new-customer-form" hidden>
                            <p>No encontramos un cliente con este RUT. Ingrese sus datos para crearlo.</p>
                            <div class="mp-new-customer-fields">
                                <div class="form-group">
                                    <label for="nuevo_apellidos">Apellidos</label>
                                    <input type="text" id="nuevo_apellidos" class="form-control mp-input-line" maxlength="45" autocomplete="family-name">
                                </div>
                                <div class="form-group">
                                    <label for="nuevo_correo">Correo</label>
                                    <input type="email" id="nuevo_correo" class="form-control mp-input-line" maxlength="45" autocomplete="email">
                                </div>
                                <div class="form-group">
                                    <label for="nuevo_telefono">Teléfono</label>
                                    <input type="tel" id="nuevo_telefono" class="form-control mp-input-line" maxlength="45" autocomplete="tel">
                                </div>
                                <button class="btn btn-secondary mp-btn-soft" id="crear_cliente" type="button">Crear cliente</button>
                            </div>
                        </div>
                    </section>
                </aside>

                <div class="mp-right-column">
                    <section class="mp-panel mp-products-panel" aria-labelledby="productos-title">
                        <div class="mp-panel-heading">
                            <span class="mp-panel-index">02</span>
                            <div>
                                <h2 id="productos-title">Agregar productos</h2>
                                <p>Selecciona productos y cantidades para la venta.</p>
                            </div>
                        </div>

                        <div class="mp-product-controls">
                            <div class="form-group">
                                <label for="select_producto">Producto</label>
                                <select id="select_producto" class="form-select mp-input-line" disabled></select>
                            </div>
                            <div class="form-group">
                                <label for="cantidad_producto">Cantidad</label>
                                <input type="number" id="cantidad_producto" class="form-control mp-input-line" value="1" min="1" step="1" disabled>
                            </div>
                            <button class="btn btn-primary mp-btn-pill" id="agregar_producto" type="button" disabled>+ Agregar producto</button>
                        </div>
                    </section>

                    <section class="mp-panel mp-detail-panel" aria-labelledby="detalle-title">
                        <div class="mp-panel-heading">
                            <span class="mp-panel-index">03</span>
                            <div>
                                <h2 id="detalle-title">Detalle de la venta</h2>
                                <p>Revisa cantidades, precios y subtotales.</p>
                            </div>
                        </div>

                        <div class="mp-table-wrap">
                            <table class="tabla-detalle">
                                <thead>
                                    <tr>
                                        <th>Producto</th>
                                        <th>Cantidad</th>
                                        <th>Precio U.</th>
                                        <th>Subtotal</th>
                                        <th style="text-align: center;">Acción</th>
                                    </tr>
                                </thead>
                                <tbody id="tabla_detalle">
                                    <tr>
                                        <td colspan="5" class="tabla-empty">No hay productos agregados a la venta.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="total-box">
                            <span>Total General</span>
                            <strong>$<span id="total_general">0</span></strong>
                        </div>
                    </section>

                    <section class="mp-panel mp-checkout-panel" aria-labelledby="pago-title">
                        <div class="mp-panel-heading">
                            <span class="mp-panel-index">03</span>
                            <div>
                                <h2 id="pago-title">Pago y cierre</h2>
                                <p>Elige el medio de pago y registra la venta.</p>
                            </div>
                        </div>
                        <div class="mp-checkout-controls">
                            <div class="form-group">
                                <label for="id_medio_pago">Medio de Pago</label>
                                <select id="id_medio_pago" class="form-select mp-input-line">
                                    <?php foreach ($mediosPago as $mp): ?>
                                        <option value="<?= $mp['id_medio_pago'] ?>"><?= htmlspecialchars($mp['nombre_medio']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button class="btn btn-success mp-btn-pill" id="finalizar_venta" type="button" disabled>Guardar y Registrar Venta</button>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </main>

    <div id="toast-container" class="toast-container" aria-live="polite" aria-atomic="true"></div>
</div>

<!-- Carga del script JS externo -->
<script src="../js/registrar_venta.js?v=<?= (int) filemtime(__DIR__ . '/../js/registrar_venta.js') ?>"></script>
</body>
</html>