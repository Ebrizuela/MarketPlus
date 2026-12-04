<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/imagenes_productos.php';
require_once __DIR__ . '/../funciones/pagos_helper.php';

aplicarCabecerasSeguridadPago();

$pdo = conectar();
inicializarInfraestructuraPagos($pdo);
limpiarReservasExpiradas($pdo);

$columnaEstadoExiste = $pdo->query("SHOW COLUMNS FROM Productos LIKE 'estado'")->rowCount() > 0;
$baseUrl = baseUrlLimpia();
$sessionId = session_id();

$esAdmin = esAdmin();
$estaLogueado = estaLogueado();
$rolActual = $_SESSION['usuario']['rol'] ?? null;

if (!isset($_SESSION['carrito']) || !is_array($_SESSION['carrito'])) {
    $_SESSION['carrito'] = [];
}
if (!isset($_SESSION['checkout_modalidad'])) {
    $_SESSION['checkout_modalidad'] = 'retiro';
}

$mensaje = '';
if (isset($_SESSION['mensaje_flash'])) {
    $mensaje = $_SESSION['mensaje_flash'];
    unset($_SESSION['mensaje_flash']);
}

function construirVistaCarrito(PDO $pdo, string $sessionId, bool $columnaEstadoExiste): array {
    $items = [];
    $subtotalProductos = 0;
    $advertencias = [];

    foreach ($_SESSION['carrito'] as $idProd => $itemSesion) {
        $idProd = (int)$idProd;
        $prodBd = obtenerStockDisponible($pdo, $idProd, $sessionId, $columnaEstadoExiste);

        if (!$prodBd) {
            $advertencias[] = "El producto '" . ($itemSesion['nombre'] ?? "#{$idProd}") . "' ya no está disponible y fue retirado del carrito.";
            unset($_SESSION['carrito'][$idProd]);
            continue;
        }

        $cantidad = max(1, (int)($itemSesion['cantidad'] ?? 1));
        $stockDisp = (int)$prodBd['stock_disponible'];

        if ($stockDisp <= 0) {
            $advertencias[] = "Sin stock disponible en este momento para '{$prodBd['nombre']}'.";
        } elseif ($cantidad > $stockDisp) {
            $cantidad = $stockDisp;
            $_SESSION['carrito'][$idProd]['cantidad'] = $cantidad;
            $advertencias[] = "La cantidad de '{$prodBd['nombre']}' se ajustó al stock disponible ({$stockDisp} un.).";
        }

        $precioUnit = (int)round($prodBd['precio']);
        $subtotal = $precioUnit * $cantidad;
        $subtotalProductos += $subtotal;

        $_SESSION['carrito'][$idProd]['nombre'] = $prodBd['nombre'];
        $_SESSION['carrito'][$idProd]['precio'] = $precioUnit;

        $items[$idProd] = [
            'id_producto'      => $idProd,
            'codigo'           => $prodBd['codigo'] ?? '',
            'nombre'           => $prodBd['nombre'],
            'precio'           => $precioUnit,
            'cantidad'         => $cantidad,
            'stock_disponible' => $stockDisp,
            'subtotal'         => $subtotal,
            'imagen_url'       => obtenerImagenProducto($prodBd, dirname(__DIR__))
        ];
    }

    $modalidad = $_SESSION['checkout_modalidad'] ?? 'retiro';
    $totales = calcularTotalesClp($subtotalProductos, $modalidad);

    return [
        'items'        => $items,
        'totales'      => $totales,
        'modalidad'    => $modalidad,
        'advertencias' => $advertencias
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $accion = $_POST['ajax_action'];

    if ($accion === 'actualizar_cantidad') {
        $idProd = (int)($_POST['id_producto'] ?? 0);
        $nuevaCant = (int)($_POST['cantidad'] ?? 1);

        if (!isset($_SESSION['carrito'][$idProd])) {
            echo json_encode(['ok' => false, 'error' => 'Producto no encontrado en el carrito.']);
            exit;
        }
        if ($nuevaCant < 1) {
            unset($_SESSION['carrito'][$idProd]);
        } else {
            $prodBd = obtenerStockDisponible($pdo, $idProd, $sessionId, $columnaEstadoExiste);
            if (!$prodBd || $prodBd['stock_disponible'] <= 0) {
                echo json_encode(['ok' => false, 'error' => 'Producto sin stock disponible actualmente.']);
                exit;
            }
            if ($nuevaCant > $prodBd['stock_disponible']) {
                echo json_encode([
                    'ok' => false,
                    'error' => "Stock insuficiente. Solo quedan {$prodBd['stock_disponible']} unidad(es) disponibles de '{$prodBd['nombre']}'.",
                    'stock_max' => $prodBd['stock_disponible']
                ]);
                exit;
            }
            $_SESSION['carrito'][$idProd]['cantidad'] = $nuevaCant;
        }
    } elseif ($accion === 'eliminar_item') {
        $idProd = (int)($_POST['id_producto'] ?? 0);
        unset($_SESSION['carrito'][$idProd]);
    } elseif ($accion === 'cambiar_modalidad') {
        $mod = ($_POST['modalidad'] ?? 'retiro') === 'despacho' ? 'despacho' : 'retiro';
        $_SESSION['checkout_modalidad'] = $mod;
    }

    $estado = construirVistaCarrito($pdo, $sessionId, $columnaEstadoExiste);
    echo json_encode([
        'ok'           => true,
        'vacio'        => empty($estado['items']),
        'items'        => $estado['items'],
        'totales'      => $estado['totales'],
        'modalidad'    => $estado['modalidad'],
        'advertencias' => $estado['advertencias']
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['vaciar_carrito'])) {
    unset($_SESSION['carrito']);
    $stmtDel = $pdo->prepare("DELETE FROM Reservas_Stock WHERE session_id = ?");
    $stmtDel->execute([$sessionId]);
    $_SESSION['mensaje_flash'] = "<div class='alert success'>Se ha vaciado el carrito de compras.</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['iniciar_pago']) && !empty($_SESSION['carrito'])) {
    $modalidad = ($_POST['modalidad_entrega'] ?? 'retiro') === 'despacho' ? 'despacho' : 'retiro';
    $_SESSION['checkout_modalidad'] = $modalidad;

    $direccion = trim($_POST['direccion_entrega'] ?? '');
    $correoCliente = trim($_POST['correo_cliente'] ?? '');
    $medioCodigo = $_POST['medio_pago'] ?? '';
    $cuotas = max(1, min(12, (int)($_POST['cuotas'] ?? 1)));

    $catalogoMedios = catalogoMediosPago();

    if (!isset($catalogoMedios[$medioCodigo])) {
        $mensaje = "<div class='alert error'>Debes seleccionar un medio de pago válido.</div>";
    } elseif ($modalidad === 'despacho' && $direccion === '') {
        $mensaje = "<div class='alert error'>Ingresa la dirección de despacho para continuar.</div>";
    } elseif (!filter_var($correoCliente, FILTER_VALIDATE_EMAIL)) {
        $mensaje = "<div class='alert error'>Ingresa un correo electrónico válido para enviarte el comprobante de compra.</div>";
    } else {
        if (!$catalogoMedios[$medioCodigo]['cuotas']) {
            $cuotas = 1;
        }

        try {
            $pdo->beginTransaction();
            limpiarReservasExpiradas($pdo);

            $stmtLibPrev = $pdo->prepare("DELETE FROM Reservas_Stock WHERE session_id = ?");
            $stmtLibPrev->execute([$sessionId]);
            $stmtExpPrev = $pdo->prepare("
                UPDATE Transacciones_Pago
                SET estado = 'REEMPLAZADA'
                WHERE session_id = ? AND estado = 'INICIADA'
            ");
            $stmtExpPrev->execute([$sessionId]);

            $detalleValidado = [];
            $subtotalProductos = 0;

            foreach ($_SESSION['carrito'] as $idProd => $itemSesion) {
                $idProd = (int)$idProd;
                $cantidad = max(1, (int)$itemSesion['cantidad']);

                $sqlProd = "SELECT id_producto, nombre, precio, stock FROM Productos WHERE id_producto = ?";
                if ($columnaEstadoExiste) {
                    $sqlProd .= " AND estado = 1";
                }
                $stmtProd = $pdo->prepare($sqlProd . " FOR UPDATE");
                $stmtProd->execute([$idProd]);
                $prodBd = $stmtProd->fetch(PDO::FETCH_ASSOC);

                if (!$prodBd) {
                    throw new Exception("El producto '{$itemSesion['nombre']}' ya no está disponible.");
                }

                $stmtResOtros = $pdo->prepare("
                    SELECT COALESCE(SUM(cantidad), 0)
                    FROM Reservas_Stock
                    WHERE id_producto = ? AND expira_en > NOW() AND session_id <> ?
                ");
                $stmtResOtros->execute([$idProd, $sessionId]);
                $reservadoOtros = (int)$stmtResOtros->fetchColumn();
                $disponibleReal = (int)$prodBd['stock'] - $reservadoOtros;

                if ($disponibleReal < $cantidad) {
                    throw new Exception("Stock insuficiente para '{$prodBd['nombre']}'. Disponible en este momento: " . max(0, $disponibleReal) . " un.");
                }

                $precioUnit = (int)round($prodBd['precio']);
                $subtotalItem = $precioUnit * $cantidad;
                $subtotalProductos += $subtotalItem;

                $detalleValidado[] = [
                    'id_producto'     => $idProd,
                    'nombre'          => $prodBd['nombre'],
                    'cantidad'        => $cantidad,
                    'precio_unitario' => $precioUnit,
                    'subtotal'        => $subtotalItem
                ];
            }

            $totales = calcularTotalesClp($subtotalProductos, $modalidad);
            $idMedioPago = obtenerOCrearIdMedioPago($pdo, $medioCodigo);

            $idCliente = null;
            $idFuncionario = null;
            if ($estaLogueado) {
                if (in_array($rolActual, ['administrador', 'supervisor', 'vendedor'], true)) {
                    $idFuncionario = $_SESSION['usuario']['id'] ?? null;
                } else {
                    $idCliente = $_SESSION['usuario']['id'] ?? null;
                }
            }

            $buyOrder = generarBuyOrderUnico();
            $tokenPago = bin2hex(random_bytes(24));
            $expiraEn = date('Y-m-d H:i:s', time() + (MINUTOS_RESERVA_STOCK * 60));
            $ipOrigen = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

            $firmaCreacion = firmarPayloadPago([
                'buy_order'  => $buyOrder,
                'token_pago' => $tokenPago,
                'monto'      => $totales['total'],
                'medio'      => $medioCodigo
            ]);

            $stmtTx = $pdo->prepare("
                INSERT INTO Transacciones_Pago (
                    buy_order, token_pago, session_id, id_cliente, id_funcionario,
                    id_medio_pago, medio_pago_codigo, cuotas, modalidad_entrega, direccion_entrega,
                    correo_cliente, subtotal_productos, monto_neto, monto_iva, costo_despacho,
                    monto_total, estado, detalle_carrito_json, firma_creacion, ip_origen, expira_en
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'INICIADA', ?, ?, ?, ?)
            ");
            $stmtTx->execute([
                $buyOrder, $tokenPago, $sessionId, $idCliente, $idFuncionario,
                $idMedioPago, $medioCodigo, $cuotas, $modalidad, $modalidad === 'despacho' ? $direccion : null,
                $correoCliente, $totales['subtotal_productos'], $totales['neto'], $totales['iva'], $totales['costo_despacho'],
                $totales['total'], json_encode($detalleValidado, JSON_UNESCAPED_UNICODE), $firmaCreacion, $ipOrigen, $expiraEn
            ]);

            $stmtInsRes = $pdo->prepare("
                INSERT INTO Reservas_Stock (buy_order, session_id, id_producto, cantidad, expira_en)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($detalleValidado as $det) {
                $stmtInsRes->execute([$buyOrder, $sessionId, $det['id_producto'], $det['cantidad'], $expiraEn]);
            }

            $pdo->commit();

            $urlPasarela = $baseUrl . "/public/pasarela_sandbox.php?" . http_build_query([
                'buy_order' => $buyOrder,
                'token'     => $tokenPago,
                'sig'       => $firmaCreacion
            ]);
            header("Location: " . $urlPasarela);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $mensaje = "<div class='alert error'>" . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
        }
    }
}

$vista = construirVistaCarrito($pdo, $sessionId, $columnaEstadoExiste);
$itemsCarrito = $vista['items'];
$totales = $vista['totales'];
$modalidadActual = $vista['modalidad'];
$catalogoMedios = catalogoMediosPago();
$correoPrefill = $_POST['correo_cliente'] ?? obtenerCorreoUsuarioActual($pdo);
$direccionPrefill = $_POST['direccion_entrega'] ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Carrito de Compras y Checkout - MarketPlus</title>
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/estilos.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/marketplus-theme.css?v=1">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/checkout_marketplus.css?v=1">
</head>
<body>

<div class="container">

    <div id="alerta-dinamica">
        <?php echo $mensaje; ?>
        <?php foreach ($vista['advertencias'] as $adv): ?>
            <div class="alert warning"><?php echo htmlspecialchars($adv, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endforeach; ?>
    </div>

    <div class="header">
        <div>
            <h2 style="margin:0; color: #2563eb;">MarketPlus</h2>
        </div>

        <div style="display: flex; gap: 15px; align-items: center;">
            <?php if ($esAdmin): ?>
                <span style="background: #10b981; color: white; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">Modo Admin</span>
            <?php elseif ($estaLogueado): ?>
                <span style="background: #3b82f6; color: white; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">
                    Modo <?php echo htmlspecialchars(ucfirst($rolActual)); ?>
                </span>
            <?php else: ?>
                <span style="background: #f1f5f9; color: #64748b; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">Invitado</span>
            <?php endif; ?>

            <div class="menu-hamburguesa-container">
                <button class="btn-hamburguesa" aria-label="Abrir menú">☰ Menú</button>
                <div class="menu-desplegable">
                    <a href="<?php echo $baseUrl; ?>/index.php">Catálogo Principal</a>
                    <a href="<?php echo $baseUrl; ?>/public/carrito.php">Ver Carrito</a>
                    <a href="<?php echo $baseUrl; ?>/supervisor/devoluciones.php">Gestor de Devoluciones</a>
                    <div class="menu-divider"></div>
                    <?php if ($estaLogueado): ?>
                        <a href="<?php echo $baseUrl; ?>/includes/logout.php" class="item-logout">Cerrar Sesión</a>
                    <?php else: ?>
                        <a href="<?php echo $baseUrl; ?>/login.php">Iniciar Sesión</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-bottom: 20px;">Tu Carrito de Compras</h3>

        <?php if (empty($itemsCarrito)): ?>
            <p style="color: var(--text-muted); margin-bottom: 20px; text-align: center;">El carrito está vacío por el momento.</p>
            <div style="text-align: center;">
                <a href="<?php echo $baseUrl; ?>/index.php" class="btn" style="background: #000000;">Ir a Ver Productos</a>
            </div>
        <?php else: ?>
            <div class="checkout-grid">
                <div>
                    <div style="overflow-x: auto;">
                        <table style="width:100%; border-collapse: collapse; margin-bottom: 16px;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--border-color); text-align: left; font-size: 13px;">
                                    <th style="padding: 10px 8px;">Producto</th>
                                    <th style="padding: 10px 8px;">Precio Unit.</th>
                                    <th style="padding: 10px 8px;">Cantidad</th>
                                    <th style="padding: 10px 8px;">Subtotal</th>
                                    <th style="padding: 10px 8px;"></th>
                                </tr>
                            </thead>
                            <tbody id="tbody-carrito">
                                <?php foreach ($itemsCarrito as $item): ?>
                                    <tr id="fila-prod-<?php echo $item['id_producto']; ?>" style="border-bottom: 1px solid var(--border-color);">
                                        <td style="padding: 12px 8px;">
                                            <div style="display: flex; align-items: center; gap: 10px;">
                                                <?php if ($item['imagen_url']): ?>
                                                    <img src="<?php echo htmlspecialchars($item['imagen_url'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($item['nombre'], ENT_QUOTES, 'UTF-8'); ?>" class="item-img">
                                                <?php else: ?>
                                                    <div class="item-img" style="display:flex;align-items:center;justify-content:center;font-size:10px;color:#94a3b8;">Sin foto</div>
                                                <?php endif; ?>
                                                <div>
                                                    <div style="font-weight: 600; color: #0f172a;"><?php echo htmlspecialchars($item['nombre'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                    <span class="stock-tag">Stock disponible: <strong id="stock-<?php echo $item['id_producto']; ?>"><?php echo $item['stock_disponible']; ?></strong> un.</span>
                                                </div>
                                            </div>
                                        </td>
                                        <td style="padding: 12px 8px; white-space: nowrap;">$<?php echo number_format($item['precio'], 0, ',', '.'); ?></td>
                                        <td style="padding: 12px 8px;">
                                            <div class="qty-control">
                                                <button type="button" class="qty-btn" onclick="cambiarCantidad(<?php echo $item['id_producto']; ?>, -1)">−</button>
                                                <input type="number"
                                                       id="qty-<?php echo $item['id_producto']; ?>"
                                                       class="qty-input"
                                                       value="<?php echo $item['cantidad']; ?>"
                                                       min="1"
                                                       max="<?php echo max(1, $item['stock_disponible']); ?>"
                                                       onchange="establecerCantidad(<?php echo $item['id_producto']; ?>, this.value)">
                                                <button type="button" class="qty-btn" onclick="cambiarCantidad(<?php echo $item['id_producto']; ?>, 1)">+</button>
                                            </div>
                                        </td>
                                        <td style="padding: 12px 8px; font-weight: 700; white-space: nowrap;" id="sub-<?php echo $item['id_producto']; ?>">
                                            $<?php echo number_format($item['subtotal'], 0, ',', '.'); ?>
                                        </td>
                                        <td style="padding: 12px 8px; text-align: right;">
                                            <button type="button" class="btn-remove" onclick="eliminarItem(<?php echo $item['id_producto']; ?>)">Eliminar</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <a href="<?php echo $baseUrl; ?>/index.php" style="display: inline-flex; align-items: center; justify-content: center; height: 40px !important; min-height: 0 !important; padding: 0 18px !important; background: #0f172a; color: #ffffff; font-size: 14px; font-weight: 600; border-radius: 8px; text-decoration: none; box-sizing: border-box;"> Seguir Comprando</a>
                        <form action="" method="POST" style="margin: 0;">
                            <button type="submit" name="vaciar_carrito" style="display: inline-flex; align-items: center; justify-content: center; height: 40px !important; min-height: 0 !important; padding: 0 18px !important; background: #ef4444; color: #ffffff; font-size: 14px; font-weight: 600; border: none; border-radius: 8px; cursor: pointer; box-sizing: border-box;" onclick="return confirm('¿Seguro que deseas vaciar el carrito?');">Vaciar Carrito</button>
                        </form>
                    </div>
                </div>

                <div class="resumen-box">

                <div class="resumen-box">
                    <form method="POST" id="form-checkout">
                        <h4 style="margin-top: 0; margin-bottom: 12px; color: #0f172a;">1. Modalidad de Entrega</h4>

                        <label class="opcion-card">
                            <input type="radio" name="modalidad_entrega" value="retiro" <?php echo $modalidadActual === 'retiro' ? 'checked' : ''; ?> onchange="cambiarModalidad('retiro')">
                            <div>
                                <strong>Retiro en Tienda MarketPlus</strong>
                                <div style="font-size: 12px; color: #64748b;">Gratis ($0 CLP) — Listo en 2 horas</div>
                            </div>
                        </label>

                        <label class="opcion-card">
                            <input type="radio" name="modalidad_entrega" value="despacho" <?php echo $modalidadActual === 'despacho' ? 'checked' : ''; ?> onchange="cambiarModalidad('despacho')">
                            <div>
                                <strong>Despacho a Domicilio</strong>
                                <div style="font-size: 12px; color: #64748b;">$<?php echo number_format(COSTO_DESPACHO_DOMICILIO, 0, ',', '.'); ?> CLP</div>
                            </div>
                        </label>

                        <div id="bloque-direccion" style="margin-bottom: 14px; display: <?php echo $modalidadActual === 'despacho' ? 'block' : 'none'; ?>;">
                            <label style="font-size: 12px; font-weight: 600; display: block; margin-bottom: 4px;">Dirección de despacho:</label>
                            <input type="text" name="direccion_entrega" id="direccion_entrega" class="form-input-mp" placeholder="Calle, número, comuna, región" value="<?php echo htmlspecialchars($direccionPrefill, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $modalidadActual === 'despacho' ? 'required' : ''; ?>>
                        </div>

                        <div style="margin-bottom: 16px;">
                            <label style="font-size: 12px; font-weight: 600; display: block; margin-bottom: 4px;">Correo para envío de comprobante:</label>
                            <input type="email" name="correo_cliente" class="form-input-mp" placeholder="tucorreo@ejemplo.cl" value="<?php echo htmlspecialchars($correoPrefill, ENT_QUOTES, 'UTF-8'); ?>" required>
                        </div>

                        <h4 style="margin: 16px 0 10px 0; color: #0f172a;">2. Medio de Pago (Pasarela Integrada)</h4>

                        <?php $primero = true; foreach ($catalogoMedios as $codigo => $info): ?>
                            <label class="opcion-card">
                                <input type="radio" name="medio_pago" value="<?php echo $codigo; ?>" <?php echo $primero ? 'checked' : ''; ?> onchange="toggleCuotas('<?php echo $codigo; ?>')">
                                <div>
                                    <strong><?php echo htmlspecialchars($info['titulo'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <div style="font-size: 12px; color: #64748b;"><?php echo htmlspecialchars($info['descripcion'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                            </label>
                        <?php $primero = false; endforeach; ?>

                        <div id="bloque-cuotas" style="display: none; margin-bottom: 14px; background: #fff; padding: 10px; border-radius: 8px; border: 1px solid #cbd5e1;">
                            <label style="font-size: 12px; font-weight: 600; display: block; margin-bottom: 4px;">Seleccionar cuotas (Tarjeta de Crédito):</label>
                            <select name="cuotas" id="select-cuotas" class="form-input-mp">
                                <option value="1">1 cuota sin interés</option>
                                <option value="3">3 cuotas sin interés</option>
                                <option value="6">6 cuotas sin interés</option>
                                <option value="12">12 cuotas</option>
                            </select>
                        </div>

                        <h4 style="margin: 16px 0 10px 0; color: #0f172a;">3. Resumen del Pedido (CLP)</h4>
                        <div class="resumen-linea">
                            <span>Subtotal productos (IVA incl.)</span>
                            <strong id="res-subtotal">$<?php echo number_format($totales['subtotal_productos'], 0, ',', '.'); ?></strong>
                        </div>
                        <div class="resumen-linea">
                            <span>Valor Neto</span>
                            <span id="res-neto">$<?php echo number_format($totales['neto'], 0, ',', '.'); ?></span>
                        </div>
                        <div class="resumen-linea">
                            <span>IVA (19%)</span>
                            <span id="res-iva">$<?php echo number_format($totales['iva'], 0, ',', '.'); ?></span>
                        </div>
                        <div class="resumen-linea">
                            <span>Costo de entrega</span>
                            <span id="res-despacho">$<?php echo number_format($totales['costo_despacho'], 0, ',', '.'); ?></span>
                        </div>
                        <div class="resumen-total">
                            <span>Total a Pagar</span>
                            <span id="res-total">$<?php echo number_format($totales['total'], 0, ',', '.'); ?> CLP</span>
                        </div>

                        <button type="submit" name="iniciar_pago" class="btn" style="width: 100%; margin-top: 16px; background: #10b981; color: white; padding: 13px; font-size: 15px; border: none; border-radius: 8px; cursor: pointer; font-weight: 700;">
                            Continuar al Pago Seguro 
                        </button>

                        <div class="badge-seguridad">
                            🔒 <strong>Pago Protegido:</strong> Reservaremos tu stock por <?php echo MINUTOS_RESERVA_STOCK; ?> minutos. MarketPlus no almacena datos de tu tarjeta (PCI-DSS) y valida cada transacción con firma criptográfica.
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function formatearClp(valor) {
    return '$' + Number(valor).toLocaleString('es-CL');
}

function mostrarAlerta(tipo, texto) {
    const cont = document.getElementById('alerta-dinamica');
    cont.innerHTML = `<div class="alert ${tipo}">${texto}</div>`;
}

function actualizarTotalesDOM(totales) {
    document.getElementById('res-subtotal').textContent = formatearClp(totales.subtotal_productos);
    document.getElementById('res-neto').textContent = formatearClp(totales.neto);
    document.getElementById('res-iva').textContent = formatearClp(totales.iva);
    document.getElementById('res-despacho').textContent = formatearClp(totales.costo_despacho);
    document.getElementById('res-total').textContent = formatearClp(totales.total) + ' CLP';
}

async function enviarAccionCarrito(payload) {
    const fd = new FormData();
    Object.keys(payload).forEach(k => fd.append(k, payload[k]));

    const resp = await fetch('carrito.php', { method: 'POST', body: fd });
    return await resp.json();
}

async function cambiarCantidad(idProd, delta) {
    const input = document.getElementById('qty-' + idProd);
    const actual = parseInt(input.value, 10) || 1;
    const nueva = actual + delta;
    if (nueva < 1) {
        if (confirm('¿Eliminar este producto del carrito?')) {
            await eliminarItem(idProd);
        }
        return;
    }
    await establecerCantidad(idProd, nueva);
}

async function establecerCantidad(idProd, nuevaCantidad) {
    const input = document.getElementById('qty-' + idProd);
    const cant = parseInt(nuevaCantidad, 10);
    if (isNaN(cant) || cant < 1) {
        await eliminarItem(idProd);
        return;
    }

    const data = await enviarAccionCarrito({
        ajax_action: 'actualizar_cantidad',
        id_producto: idProd,
        cantidad: cant
    });

    if (!data.ok) {
        mostrarAlerta('error', data.error);
        if (data.stock_max) {
            input.value = data.stock_max;
        }
        return;
    }

    document.getElementById('alerta-dinamica').innerHTML = '';
    if (data.vacio) {
        window.location.reload();
        return;
    }

    const item = data.items[idProd];
    if (item) {
        input.value = item.cantidad;
        input.max = item.stock_disponible;
        document.getElementById('sub-' + idProd).textContent = formatearClp(item.subtotal);
        document.getElementById('stock-' + idProd).textContent = item.stock_disponible;
    }
    actualizarTotalesDOM(data.totales);
}

async function eliminarItem(idProd) {
    const data = await enviarAccionCarrito({
        ajax_action: 'eliminar_item',
        id_producto: idProd
    });
    if (data.vacio) {
        window.location.reload();
        return;
    }
    const fila = document.getElementById('fila-prod-' + idProd);
    if (fila) fila.remove();
    actualizarTotalesDOM(data.totales);
}

async function cambiarModalidad(modalidad) {
    const bloqueDir = document.getElementById('bloque-direccion');
    const inputDir = document.getElementById('direccion_entrega');
    bloqueDir.style.display = modalidad === 'despacho' ? 'block' : 'none';
    inputDir.required = modalidad === 'despacho';

    const data = await enviarAccionCarrito({
        ajax_action: 'cambiar_modalidad',
        modalidad: modalidad
    });
    if (data.ok) {
        actualizarTotalesDOM(data.totales);
    }
}

function toggleCuotas(codigo) {
    const bloque = document.getElementById('bloque-cuotas');
    bloque.style.display = (codigo === 'credito_cuotas') ? 'block' : 'none';
}
</script>

</body>
</html>