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
limpiarReservasExpiradas($pdo);

$baseUrl = baseUrlLimpia();
$esAdmin = esAdmin();
$estaLogueado = estaLogueado();
$rolActual = $_SESSION['usuario']['rol'] ?? null;

$buyOrder = trim($_GET['buy_order'] ?? '');
$token = trim($_GET['token'] ?? '');
$sig = trim($_GET['sig'] ?? '');

$stmt = $pdo->prepare("SELECT * FROM Transacciones_Pago WHERE buy_order = ? AND token_pago = ? LIMIT 1");
$stmt->execute([$buyOrder, $token]);
$tx = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$tx) {
    $_SESSION['mensaje_flash'] = "<div class='alert error'>Transacción no encontrada o token inválido.</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

$firmaValida = verificarFirmaPago([
    'buy_order'  => $tx['buy_order'],
    'token_pago' => $tx['token_pago'],
    'monto'      => (int)$tx['monto_total'],
    'medio'      => $tx['medio_pago_codigo']
], $sig);

if (!$firmaValida) {
    $_SESSION['mensaje_flash'] = "<div class='alert error'>Error de seguridad: firma criptográfica de la transacción inválida.</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

if ($tx['estado'] === 'APROBADO') {
    $firmaRet = firmarPayloadPago([
        'buy_order' => $tx['buy_order'],
        'token'     => $tx['token_pago'],
        'status'    => 'APROBADO',
        'auth_code' => $tx['codigo_autorizacion'],
        'motivo'    => ''
    ]);
    header("Location: " . $baseUrl . "/public/retorno_pago.php?" . http_build_query([
        'buy_order' => $tx['buy_order'],
        'token'     => $tx['token_pago'],
        'status'    => 'APROBADO',
        'auth_code' => $tx['codigo_autorizacion'],
        'motivo'    => '',
        'sig'       => $firmaRet
    ]));
    exit;
}

if ($tx['estado'] !== 'INICIADA' || strtotime($tx['expira_en']) <= time()) {
    $_SESSION['mensaje_flash'] = "<div class='alert error'>La reserva de stock de 10 minutos expiró o la transacción ya no está vigente. Intenta nuevamente desde tu carrito.</div>";
    header("Location: " . $baseUrl . "/public/carrito.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resultado_sandbox'])) {
    $resultado = $_POST['resultado_sandbox'];
    $status = 'CANCELADO';
    $authCode = '';
    $motivo = 'Transacción cancelada por el usuario en la pasarela.';

    if ($resultado === 'aprobar') {
        $status = 'APROBADO';
        $authCode = 'AUTH-' . strtoupper(bin2hex(random_bytes(4)));
        $motivo = '';
    }

    $firmaCallback = firmarPayloadPago([
        'buy_order' => $tx['buy_order'],
        'token'     => $tx['token_pago'],
        'status'    => $status,
        'auth_code' => $authCode,
        'motivo'    => $motivo
    ]);

    header("Location: " . $baseUrl . "/public/retorno_pago.php?" . http_build_query([
        'buy_order' => $tx['buy_order'],
        'token'     => $tx['token_pago'],
        'status'    => $status,
        'auth_code' => $authCode,
        'motivo'    => $motivo,
        'sig'       => $firmaCallback
    ]));
    exit;
}

$catalogo = catalogoMediosPago();
$medioInfo = $catalogo[$tx['medio_pago_codigo']] ?? ['titulo' => 'Pasarela de Pago', 'descripcion' => ''];
$segundosRestantes = max(0, strtotime($tx['expira_en']) - time());
$montoCuota = $tx['cuotas'] > 1 ? (int)round($tx['monto_total'] / $tx['cuotas']) : (int)$tx['monto_total'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pasarela de Pago Segura - MarketPlus</title>
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/estilos.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/marketplus-theme.css?v=1">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/css/checkout_marketplus.css?v=5">
</head>
<body>

<div class="container">

    <div class="header">
        <div>
            <h2 style="margin:0; color: #2563eb;">MarketPlus</h2>
        </div>

        <div style="display: flex; gap: 12px; align-items: center;">
            <?php if ($esAdmin): ?>
                <span style="background: #10b981; color: white; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">Modo Admin</span>
            <?php elseif ($estaLogueado): ?>
                <span style="background: #3b82f6; color: white; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">
                    Modo <?php echo htmlspecialchars(ucfirst($rolActual)); ?>
                </span>
            <?php else: ?>
                <span style="background: #f1f5f9; color: #64748b; padding: 6px 12px; border-radius: 20px; font-weight: 600; font-size: 13px;">Invitado</span>
            <?php endif; ?>

            <span class="gw-secure-badge">🔒 Checkout Seguro</span>
        </div>
    </div>

    <div class="card gw-card-shell">
        <div class="gw-top-info">
            <div>
                <h3 style="margin: 0 0 4px 0; color: #0f172a;">Pasarela de Pago MarketPlus</h3>
                <div class="gw-subtitle">
                    <?php echo htmlspecialchars($medioInfo['titulo'] . ' — ' . $medioInfo['descripcion'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            </div>
            <div class="gw-timer">
                ⏱ Stock reservado por: <span id="countdown">--:--</span>
            </div>
        </div>

        <div class="gw-grid-layout">
            <div>
                <?php if (in_array($tx['medio_pago_codigo'], ['debito_webpay', 'credito_cuotas'], true)): ?>
                    <div class="gw-field">
                        <label>Número de Tarjeta</label>
                        <input type="text" placeholder="4532 •••• •••• 1234" maxlength="19" autocomplete="off">
                    </div>
                    <div class="gw-grid-2">
                        <div class="gw-field">
                            <label>Vencimiento</label>
                            <input type="text" placeholder="12/28" maxlength="5" autocomplete="off">
                        </div>
                        <div class="gw-field">
                            <label>CVV</label>
                            <input type="password" placeholder="•••" maxlength="4" autocomplete="off">
                        </div>
                    </div>
                <?php elseif ($tx['medio_pago_codigo'] === 'transferencia'): ?>
                    <div class="gw-field">
                        <label>Selecciona tu Banco</label>
                        <select>
                            <option>BancoEstado</option>
                            <option>Banco de Chile</option>
                            <option>Banco Santander</option>
                            <option>BCI</option>
                            <option>Scotiabank</option>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="gw-field">
                        <label>Billetera Digital</label>
                        <input type="text" value="Cuenta verificada: <?php echo htmlspecialchars($tx['correo_cliente'], ENT_QUOTES, 'UTF-8'); ?>" readonly>
                    </div>
                <?php endif; ?>

                <div class="pci-note">
                    🔐 Comunicación protegida con token único y firma HMAC-SHA256. Cumplimiento PCI-DSS: ningún PAN/CVV se transmite ni guarda en el servidor de MarketPlus.
                </div>
            </div>

            <div class="resumen-box">
                <h4 style="margin-top: 0; margin-bottom: 12px; color: #0f172a;">Detalle de la Transacción</h4>

                <div class="resumen-linea">
                    <span>Orden de Compra</span>
                    <strong><?php echo htmlspecialchars($tx['buy_order'], ENT_QUOTES, 'UTF-8'); ?></strong>
                </div>
                <div class="resumen-linea">
                    <span>Comprobante a</span>
                    <strong><?php echo htmlspecialchars($tx['correo_cliente'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></strong>
                </div>
                <?php if ((int)$tx['cuotas'] > 1): ?>
                    <div class="resumen-linea">
                        <span>Plan de Cuotas</span>
                        <strong><?php echo (int)$tx['cuotas']; ?> x $<?php echo number_format($montoCuota, 0, ',', '.'); ?> CLP</strong>
                    </div>
                <?php endif; ?>
                <div class="resumen-total">
                    <span>Total a Pagar</span>
                    <span>$<?php echo number_format((int)$tx['monto_total'], 0, ',', '.'); ?> CLP</span>
                </div>

                <form method="POST" style="margin-top: 16px;">
                    <button type="submit" name="resultado_sandbox" value="aprobar" class="btn-pay btn-ok">
                         Autorizar Pago ($<?php echo number_format((int)$tx['monto_total'], 0, ',', '.'); ?> CLP)
                    </button>
                    <button type="submit" name="resultado_sandbox" value="cancelar" class="btn-pay btn-cancel">
                         Cancelar y volver al carrito
                    </button>
                </form>
            </div>
        </div>
    </div>

</div>

<script>
let restante = <?php echo (int)$segundosRestantes; ?>;
const el = document.getElementById('countdown');
function actualizarReloj() {
    if (restante <= 0) {
        el.textContent = '00:00 (Expirado)';
        window.location.href = '<?php echo $baseUrl; ?>/public/carrito.php';
        return;
    }
    const min = String(Math.floor(restante / 60)).padStart(2, '0');
    const seg = String(restante % 60).padStart(2, '0');
    el.textContent = `${min}:${seg}`;
    restante--;
}
actualizarReloj();
setInterval(actualizarReloj, 1000);
</script>

</body>
</html>