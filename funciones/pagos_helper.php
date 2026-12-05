<?php
if (!defined('MARKETPLUS_PAYMENT_SECRET')) {
    define('MARKETPLUS_PAYMENT_SECRET', getenv('MARKETPLUS_PAYMENT_SECRET') ?: 'MP_HMAC_SANDBOX_2026_CAMBIAR_EN_PROD_9f8a7b6c');
}

if (!defined('COSTO_DESPACHO_DOMICILIO')) {
    define('COSTO_DESPACHO_DOMICILIO', 3990);
}

if (!defined('MINUTOS_RESERVA_STOCK')) {
    define('MINUTOS_RESERVA_STOCK', 10);
}

function aplicarCabecerasSeguridadPago(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    $esHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    if ($esHttps) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function baseUrlLimpia(): string {
    if (!defined('BASE_URL') || BASE_URL === '/' || BASE_URL === '') {
        return '';
    }
    return rtrim(BASE_URL, '/');
}

function inicializarInfraestructuraPagos(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Transacciones_Pago (
            id_transaccion INT AUTO_INCREMENT PRIMARY KEY,
            buy_order VARCHAR(64) NOT NULL UNIQUE,
            token_pago VARCHAR(128) NOT NULL UNIQUE,
            session_id VARCHAR(128) NOT NULL,
            id_cliente INT NULL,
            id_funcionario INT NULL,
            id_medio_pago INT NOT NULL,
            medio_pago_codigo VARCHAR(40) NOT NULL,
            cuotas INT NOT NULL DEFAULT 1,
            modalidad_entrega VARCHAR(30) NOT NULL DEFAULT 'retiro',
            direccion_entrega VARCHAR(255) NULL,
            correo_cliente VARCHAR(150) NULL,
            subtotal_productos INT NOT NULL,
            monto_neto INT NOT NULL,
            monto_iva INT NOT NULL,
            costo_despacho INT NOT NULL DEFAULT 0,
            monto_total INT NOT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'INICIADA',
            codigo_autorizacion VARCHAR(64) NULL,
            motivo_rechazo VARCHAR(255) NULL,
            id_venta INT NULL,
            detalle_carrito_json TEXT NOT NULL,
            firma_creacion VARCHAR(128) NOT NULL,
            ip_origen VARCHAR(45) NULL,
            expira_en DATETIME NOT NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Reservas_Stock (
            id_reserva INT AUTO_INCREMENT PRIMARY KEY,
            buy_order VARCHAR(64) NOT NULL,
            session_id VARCHAR(128) NOT NULL,
            id_producto INT NOT NULL,
            cantidad INT NOT NULL,
            expira_en DATETIME NOT NULL,
            creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_reserva_prod (id_producto, expira_en),
            INDEX idx_reserva_order (buy_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function catalogoMediosPago(): array {
    return [
        'debito_webpay' => [
            'nombre_bd'   => 'Tarjeta de Débito (Redcompra / Webpay Plus)',
            'titulo'      => 'Tarjetas de Débito',
            'descripcion' => 'Redcompra / Webpay Plus',
            'cuotas'      => false
        ],
        'credito_cuotas' => [
            'nombre_bd'   => 'Tarjeta de Crédito (Visa / Mastercard / Amex)',
            'titulo'      => 'Tarjetas de Crédito',
            'descripcion' => 'Visa, Mastercard, American Express (1 a 12 cuotas)',
            'cuotas'      => true
        ],
        'transferencia' => [
            'nombre_bd'   => 'Transferencia Electrónica (Khipu / ETpay)',
            'titulo'      => 'Transferencia Electrónica Simplificada',
            'descripcion' => 'Khipu / ETpay o botón bancario',
            'cuotas'      => false
        ],
        'billetera_digital' => [
            'nombre_bd'   => 'Billetera Digital (Mercado Pago / Onepay)',
            'titulo'      => 'Billeteras Digitales',
            'descripcion' => 'Mercado Pago / Onepay',
            'cuotas'      => false
        ]
    ];
}

function obtenerOCrearIdMedioPago(PDO $pdo, string $codigo): int {
    $catalogo = catalogoMediosPago();
    $nombre = $catalogo[$codigo]['nombre_bd'] ?? $catalogo['debito_webpay']['nombre_bd'];

    
    $columnas = $pdo->query("SHOW COLUMNS FROM Medio_pago")->fetchAll(PDO::FETCH_ASSOC);
    $colTexto = 'nombre';
    $esAutoInc = false;
    foreach ($columnas as $c) {
        if ($c['Field'] === 'id_medio_pago') {
            $esAutoInc = stripos((string)($c['Extra'] ?? ''), 'auto_increment') !== false;
        } else {
            $colTexto = $c['Field'];
            break;
        }
    }

    $stmt = $pdo->prepare("SELECT id_medio_pago FROM Medio_pago WHERE `{$colTexto}` = ? LIMIT 1");
    $stmt->execute([$nombre]);
    $existente = $stmt->fetchColumn();
    if ($existente) {
        return (int)$existente;
    }

    if ($esAutoInc) {
        $stmtIns = $pdo->prepare("INSERT INTO Medio_pago (`{$colTexto}`) VALUES (?)");
        $stmtIns->execute([$nombre]);
        return (int)$pdo->lastInsertId();
    }

    $nextId = (int)$pdo->query("SELECT COALESCE(MAX(id_medio_pago), 0) + 1 FROM Medio_pago")->fetchColumn();
    $stmtIns = $pdo->prepare("INSERT INTO Medio_pago (id_medio_pago, `{$colTexto}`) VALUES (?, ?)");
    $stmtIns->execute([$nextId, $nombre]);
    return $nextId;
}

function limpiarReservasExpiradas(PDO $pdo): void {
    $pdo->exec("DELETE FROM Reservas_Stock WHERE expira_en < NOW()");
    $pdo->exec("
        UPDATE Transacciones_Pago
        SET estado = 'EXPIRADA', motivo_rechazo = 'Tiempo de reserva (10 minutos) expirado.'
        WHERE estado = 'INICIADA' AND expira_en < NOW()
    ");
}

function obtenerStockDisponible(PDO $pdo, int $idProducto, string $sessionIdActual, bool $columnaEstadoExiste): ?array {
    limpiarReservasExpiradas($pdo);

    $sql = "SELECT id_producto, codigo, nombre, precio, stock, imagen FROM Productos WHERE id_producto = ?";
    if ($columnaEstadoExiste) {
        $sql .= " AND estado = 1";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$idProducto]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) {
        return null;
    }

    $stmtRes = $pdo->prepare("
        SELECT COALESCE(SUM(cantidad), 0)
        FROM Reservas_Stock
        WHERE id_producto = ? AND expira_en > NOW() AND session_id <> ?
    ");
    $stmtRes->execute([$idProducto, $sessionIdActual]);
    $reservadoOtros = (int)$stmtRes->fetchColumn();

    $prod['stock_disponible'] = max(0, (int)$prod['stock'] - $reservadoOtros);
    return $prod;
}

function calcularTotalesClp(int $subtotalProductos, string $modalidadEntrega): array {
    $neto = (int)round($subtotalProductos / 1.19);
    $iva  = $subtotalProductos - $neto;
    $costoDespacho = ($modalidadEntrega === 'despacho' && $subtotalProductos > 0) ? COSTO_DESPACHO_DOMICILIO : 0;
    $total = $subtotalProductos + $costoDespacho;

    return [
        'subtotal_productos' => $subtotalProductos,
        'neto'               => $neto,
        'iva'                => $iva,
        'costo_despacho'     => $costoDespacho,
        'total'              => $total
    ];
}

function firmarPayloadPago(array $datos): string {
    ksort($datos);
    $cadena = http_build_query($datos, '', '&', PHP_QUERY_RFC3986);
    return hash_hmac('sha256', $cadena, MARKETPLUS_PAYMENT_SECRET);
}

function verificarFirmaPago(array $datos, string $firmaRecibida): bool {
    if ($firmaRecibida === '') {
        return false;
    }
    $esperada = firmarPayloadPago($datos);
    return hash_equals($esperada, $firmaRecibida);
}

function generarBuyOrderUnico(): string {
    return 'MP-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function obtenerCorreoUsuarioActual(PDO $pdo): string {
    if (empty($_SESSION['usuario'])) {
        return '';
    }
    if (!empty($_SESSION['usuario']['correo'])) {
        return (string)$_SESSION['usuario']['correo'];
    }
    $id = $_SESSION['usuario']['id'] ?? null;
    $rol = $_SESSION['usuario']['rol'] ?? '';
    if (!$id) {
        return '';
    }
    if (in_array($rol, ['administrador', 'supervisor', 'vendedor'], true)) {
        $stmt = $pdo->prepare("SELECT correo FROM funcionarios WHERE id_funcionario = ? LIMIT 1");
    } else {
        $stmt = $pdo->prepare("SELECT correo FROM Clientes WHERE id_cliente = ? LIMIT 1");
    }
    $stmt->execute([$id]);
    return (string)($stmt->fetchColumn() ?: '');
}

function enviarComprobanteCorreo(string $correoDestino, array $tx, array $items): bool {
    if (!filter_var($correoDestino, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $asunto = "Comprobante de compra MarketPlus - Orden {$tx['buy_order']}";
    $lineas = [];
    $lineas[] = "Hola, gracias por tu compra en MarketPlus.";
    $lineas[] = "";
    $lineas[] = "N° de Orden: {$tx['buy_order']}";
    $lineas[] = "N° de Venta: #{$tx['id_venta']}";
    $lineas[] = "Estado del Pedido: Pagado / En preparación";
    $lineas[] = "Código de Autorización: {$tx['codigo_autorizacion']}";
    $lineas[] = "Modalidad de Entrega: " . ($tx['modalidad_entrega'] === 'despacho' ? "Despacho a domicilio ({$tx['direccion_entrega']})" : "Retiro en tienda");
    $lineas[] = "";
    $lineas[] = "Detalle de Productos:";
    foreach ($items as $it) {
        $lineas[] = "- {$it['nombre']} x{$it['cantidad']} = $" . number_format((int)$it['subtotal'], 0, ',', '.') . " CLP";
    }
    $lineas[] = "";
    $lineas[] = "Neto: $" . number_format((int)$tx['monto_neto'], 0, ',', '.') . " CLP";
    $lineas[] = "IVA (19%): $" . number_format((int)$tx['monto_iva'], 0, ',', '.') . " CLP";
    $lineas[] = "Despacho: $" . number_format((int)$tx['costo_despacho'], 0, ',', '.') . " CLP";
    $lineas[] = "TOTAL PAGADO: $" . number_format((int)$tx['monto_total'], 0, ',', '.') . " CLP";

    $cuerpo = implode("\r\n", $lineas);
    $headers = "From: no-reply@marketplus.cl\r\nContent-Type: text/plain; charset=UTF-8\r\n";

    return @mail($correoDestino, $asunto, $cuerpo, $headers);
}