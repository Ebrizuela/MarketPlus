<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/pagos_helper.php';

aplicarCabecerasSeguridadPago();

$pdo = conectar();
inicializarInfraestructuraPagos($pdo);

$baseUrl = baseUrlLimpia();
$columnaEstadoExiste = $pdo->query("SHOW COLUMNS FROM Productos LIKE 'estado'")->rowCount() > 0;

$buyOrder = trim($_GET['buy_order'] ?? '');
$token    = trim($_GET['token'] ?? '');
$status   = trim($_GET['status'] ?? '');
$authCode = trim($_GET['auth_code'] ?? '');
$motivo   = trim($_GET['motivo'] ?? '');
$sig      = trim($_GET['sig'] ?? '');

$firmaValida = verificarFirmaPago([
    'buy_order' => $buyOrder,
    'token'     => $token,
    'status'    => $status,
    'auth_code' => $authCode,
    'motivo'    => $motivo
], $sig);

if (!$firmaValida || $buyOrder === '' || $token === '') {
    $_SESSION['mensaje_flash'] = "<div class='alert error'>Alerta de seguridad: no se pudo verificar la firma criptográfica de la pasarela. No se realizó ningún cargo.</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

$correoEnviado = false;
$txFinal = null;
$itemsFinal = [];

try {
    $pdo->beginTransaction();

    $stmtTx = $pdo->prepare("SELECT * FROM Transacciones_Pago WHERE buy_order = ? AND token_pago = ? FOR UPDATE");
    $stmtTx->execute([$buyOrder, $token]);
    $tx = $stmtTx->fetch(PDO::FETCH_ASSOC);

    if (!$tx) {
        $pdo->rollBack();
        $_SESSION['mensaje_flash'] = "<div class='alert error'>La orden de compra no existe en el sistema.</div>";
        header("Location: " . $baseUrl . "/public/carrito.php");
        exit;
    }

    if ($tx['estado'] === 'APROBADO') {
        $pdo->commit();
        $txFinal = $tx;
        $itemsFinal = json_decode($tx['detalle_carrito_json'], true) ?: [];
    } elseif ($tx['estado'] !== 'INICIADA') {
        $pdo->commit();
        $msgPrevio = $tx['motivo_rechazo'] ?: 'La transacción ya fue finalizada anteriormente.';
        $_SESSION['mensaje_flash'] = "<div class='alert error'>" . htmlspecialchars($msgPrevio, ENT_QUOTES, 'UTF-8') . " Tus productos siguen en el carrito.</div>";
        header("Location: " . $baseUrl . "/public/carrito.php");
        exit;
    } elseif ($status !== 'APROBADO' || $authCode === '') {
        $estadoNuevo = ($status === 'CANCELADO') ? 'CANCELADO' : 'RECHAZADO';
        $motivoFinal = $motivo !== '' ? $motivo : 'El pago no fue autorizado por la pasarela.';

        $stmtUpd = $pdo->prepare("
            UPDATE Transacciones_Pago
            SET estado = ?, motivo_rechazo = ?
            WHERE id_transaccion = ?
        ");
        $stmtUpd->execute([$estadoNuevo, $motivoFinal, $tx['id_transaccion']]);

        $stmtLib = $pdo->prepare("DELETE FROM Reservas_Stock WHERE buy_order = ?");
        $stmtLib->execute([$tx['buy_order']]);

        $pdo->commit();

        $_SESSION['mensaje_flash'] = "<div class='alert error'><strong>Pago no completado:</strong> " . htmlspecialchars($motivoFinal, ENT_QUOTES, 'UTF-8') . " Tus productos se mantienen intactos en el carrito para reintentar con el mismo u otro medio de pago.</div>";
        header("Location: " . $baseUrl . "/public/carrito.php");
        exit;
    } else {
        $items = json_decode($tx['detalle_carrito_json'], true) ?: [];
        if (empty($items)) {
            throw new Exception("La transacción no contiene productos válidos.");
        }

        foreach ($items as $it) {
            $sqlProd = "SELECT stock, nombre FROM Productos WHERE id_producto = ?";
            if ($columnaEstadoExiste) {
                $sqlProd .= " AND estado = 1";
            }
            $stmtProd = $pdo->prepare($sqlProd . " FOR UPDATE");
            $stmtProd->execute([(int)$it['id_producto']]);
            $prodBd = $stmtProd->fetch(PDO::FETCH_ASSOC);

            if (!$prodBd || (int)$prodBd['stock'] < (int)$it['cantidad']) {
                throw new Exception("El stock del producto '{$it['nombre']}' cambió durante el pago. Se anuló el cobro.");
            }
        }

        $logSeguro = substr(
            "Estado: Pagado/En preparacion | Orden: {$tx['buy_order']} | Auth: {$authCode} | Entrega: {$tx['modalidad_entrega']} | Cuotas: {$tx['cuotas']}",
            0,
            245
        );

        $stmtVenta = $pdo->prepare("
            INSERT INTO Ventas
                (id_funcionario, id_cliente, id_medio_pago, total_venta, fecha_hora, ip_origen, logs_seguridad)
            VALUES (?, ?, ?, ?, NOW(), ?, ?)
        ");
        $stmtVenta->execute([
            $tx['id_funcionario'],
            $tx['id_cliente'],
            $tx['id_medio_pago'],
            $tx['monto_total'],
            $tx['ip_origen'] ?: ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $logSeguro
        ]);
        $idVenta = (int)$pdo->lastInsertId();

        $stmtDetalle = $pdo->prepare("
            INSERT INTO Detalle_Ventas
                (id_ventas, id_producto, cantidad, precio_unitario, subtotal)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmtDescStock = $pdo->prepare("UPDATE Productos SET stock = stock - ? WHERE id_producto = ?");

        foreach ($items as $it) {
            $stmtDetalle->execute([
                $idVenta,
                (int)$it['id_producto'],
                (int)$it['cantidad'],
                (int)$it['precio_unitario'],
                (int)$it['subtotal']
            ]);
            $stmtDescStock->execute([(int)$it['cantidad'], (int)$it['id_producto']]);
        }

        $stmtOk = $pdo->prepare("
            UPDATE Transacciones_Pago
            SET estado = 'APROBADO', codigo_autorizacion = ?, id_venta = ?
            WHERE id_transaccion = ?
        ");
        $stmtOk->execute([$authCode, $idVenta, $tx['id_transaccion']]);

        $stmtLib = $pdo->prepare("DELETE FROM Reservas_Stock WHERE buy_order = ?");
        $stmtLib->execute([$tx['buy_order']]);

        $pdo->commit();

        unset($_SESSION['carrito']);

        $tx['estado'] = 'APROBADO';
        $tx['codigo_autorizacion'] = $authCode;
        $tx['id_venta'] = $idVenta;
        $txFinal = $tx;
        $itemsFinal = $items;

        if (!empty($tx['correo_cliente'])) {
            $correoEnviado = enviarComprobanteCorreo($tx['correo_cliente'], $txFinal, $itemsFinal);
        }
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['mensaje_flash'] = "<div class='alert error'>No se pudo confirmar el pedido: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

$catalogo = catalogoMediosPago();
$nombreMedio = $catalogo[$txFinal['medio_pago_codigo']]['nombre_bd'] ?? 'Pasarela MarketPlus';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante de Compra #<?php echo htmlspecialchars($txFinal['buy_order'], ENT_QUOTES, 'UTF-8'); ?> - MarketPlus</title>
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/estilos.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/marketplus-theme.css?v=1">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/checkout_marketplus.css?v=2">
</head>
<body>

<div class="container">
    <div class="receipt-box">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
            <div>
                <h2 style="margin: 0; color: #2563eb;">MarketPlus — Comprobante de Compra</h2>
                <p style="margin: 4px 0 0 0; color: #64748b; font-size: 14px;">¡Gracias por tu compra! Tu pedido ya está en curso.</p>
            </div>
            <span class="status-pill">✓ Pagado / En preparación</span>
        </div>

        <div class="meta-grid">
            <div><small style="color:#64748b;">N° de Orden</small><br><strong><?php echo htmlspecialchars($txFinal['buy_order'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
            <div><small style="color:#64748b;">N° de Venta Interna</small><br><strong>#<?php echo (int)$txFinal['id_venta']; ?></strong></div>
            <div><small style="color:#64748b;">Código de Autorización</small><br><strong><?php echo htmlspecialchars($txFinal['codigo_autorizacion'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
            <div><small style="color:#64748b;">Medio de Pago</small><br><strong><?php echo htmlspecialchars($nombreMedio, ENT_QUOTES, 'UTF-8'); ?><?php echo (int)$txFinal['cuotas'] > 1 ? ' (' . (int)$txFinal['cuotas'] . ' cuotas)' : ''; ?></strong></div>
            <div><small style="color:#64748b;">Modalidad de Entrega</small><br><strong><?php echo $txFinal['modalidad_entrega'] === 'despacho' ? 'Despacho a domicilio' : 'Retiro en tienda'; ?></strong>
                <?php if ($txFinal['modalidad_entrega'] === 'despacho' && !empty($txFinal['direccion_entrega'])): ?>
                    <br><span style="font-size:12px; color:#475569;"><?php echo htmlspecialchars($txFinal['direccion_entrega'], ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
            </div>
            <div><small style="color:#64748b;">Correo de Confirmación</small><br><strong><?php echo htmlspecialchars($txFinal['correo_cliente'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></strong></div>
        </div>

        <table style="width:100%; border-collapse: collapse; margin-bottom: 18px;">
            <thead>
                <tr style="border-bottom: 2px solid #e2e8f0; text-align: left;">
                    <th style="padding: 10px 8px;">Producto</th>
                    <th style="padding: 10px 8px;">Cantidad</th>
                    <th style="padding: 10px 8px;">Precio Unit.</th>
                    <th style="padding: 10px 8px; text-align: right;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($itemsFinal as $it): ?>
                    <tr style="border-bottom: 1px solid #f1f5f9;">
                        <td style="padding: 10px 8px; font-weight: 500;"><?php echo htmlspecialchars($it['nombre'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td style="padding: 10px 8px;"><?php echo (int)$it['cantidad']; ?></td>
                        <td style="padding: 10px 8px;">$<?php echo number_format((int)$it['precio_unitario'], 0, ',', '.'); ?></td>
                        <td style="padding: 10px 8px; text-align: right; font-weight: 600;">$<?php echo number_format((int)$it['subtotal'], 0, ',', '.'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div style="max-width: 320px; margin-left: auto; font-size: 14px;">
            <div style="display:flex; justify-content:space-between; margin-bottom:6px;"><span>Neto:</span><span>$<?php echo number_format((int)$txFinal['monto_neto'], 0, ',', '.'); ?> CLP</span></div>
            <div style="display:flex; justify-content:space-between; margin-bottom:6px;"><span>IVA (19%):</span><span>$<?php echo number_format((int)$txFinal['monto_iva'], 0, ',', '.'); ?> CLP</span></div>
            <div style="display:flex; justify-content:space-between; margin-bottom:8px;"><span>Despacho:</span><span>$<?php echo number_format((int)$txFinal['costo_despacho'], 0, ',', '.'); ?> CLP</span></div>
            <div style="display:flex; justify-content:space-between; border-top:2px solid #cbd5e1; padding-top:8px; font-size:18px; font-weight:800;">
                <span>Total Pagado:</span><span>$<?php echo number_format((int)$txFinal['monto_total'], 0, ',', '.'); ?> CLP</span>
            </div>
        </div>

        <p style="font-size: 12px; color: #64748b; margin-top: 16px;">
            <?php if ($correoEnviado): ?>
                ✉️ Se ha enviado una copia de este comprobante a <strong><?php echo htmlspecialchars($txFinal['correo_cliente'], ENT_QUOTES, 'UTF-8'); ?></strong>.
            <?php else: ?>
                ℹ️ Comprobante emitido en pantalla para <strong><?php echo htmlspecialchars($txFinal['correo_cliente'], ENT_QUOTES, 'UTF-8'); ?></strong> (verifica la configuración SMTP del servidor para el envío automático de correos).
            <?php endif; ?>
        </p>

        <div class="no-print" style="display: flex; gap: 12px; justify-content: center; margin-top: 24px; flex-wrap: wrap;">
            <button onclick="window.print()" class="btn" style="background: #2563eb; color: #fff; padding: 11px 20px; border: none; border-radius: 8px; cursor: pointer; font-weight: 600;">🖨 Imprimir / Guardar PDF</button>
            <a href="<?php echo $baseUrl; ?>/index.php" class="btn" style="background: #0f172a; color: #fff; padding: 11px 20px; text-decoration: none; border-radius: 8px; font-weight: 600;">Volver al Catálogo</a>
        </div>
    </div>
</div>

</body>
</html>