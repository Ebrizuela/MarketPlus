<?php
ob_start();
session_start();

require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/auditoria_helper.php';
$pdo = conectar();

requerirRol(['administrador', 'supervisor', 'vendedor']);

$esAdmin = esAdmin();
$estaLogueado = estaLogueado();
$rolActual = $_SESSION['usuario']['rol'] ?? null;
$urlDashboard = null;
if ($rolActual === 'administrador') {
    $urlDashboard = BASE_URL . '/administrador/index.php';
} elseif ($rolActual === 'supervisor') {
    $urlDashboard = BASE_URL . '/Supervisor/index.php';
}
$mensaje = "";

if (isset($_SESSION['mensaje_flash'])) {
    $mensaje = $_SESSION['mensaje_flash'];
    unset($_SESSION['mensaje_flash']);
}

// 1. Listar ventas recientes
$ventasRecientes = [];
try {
    $sql = "SELECT v.id_ventas, v.fecha_hora, v.total_venta,
                   c.nombre AS cliente_nombre, c.apellidos AS cliente_apellido,
                   f.nombre AS func_nombre
            FROM Ventas v
            LEFT JOIN Clientes c ON v.id_cliente = c.id_cliente
            LEFT JOIN funcionarios f ON v.id_funcionario = f.id_funcionario
            ORDER BY v.id_ventas DESC
            LIMIT 50";
    $ventasRecientes = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $ventasRecientes = [];
}

// 2. Cargar productos de la venta seleccionada
$ventaSeleccionada = isset($_GET['venta']) ? intval($_GET['venta']) : 0;
$productosVenta = [];
if ($ventaSeleccionada > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT d.id_detalle, d.id_producto, d.cantidad, d.precio_unitario, d.subtotal,
                   p.nombre, p.codigo,
                   (SELECT COALESCE(SUM(dv.cantidad), 0) FROM Devoluciones dv 
                    WHERE dv.id_venta = d.id_ventas AND dv.id_producto = d.id_producto) AS ya_devuelto
            FROM Detalle_Ventas d
            INNER JOIN Productos p ON d.id_producto = p.id_producto
            WHERE d.id_ventas = ?
        ");
        $stmt->execute([$ventaSeleccionada]);
        $productosVenta = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $productosVenta = [];
    }
}

// 3. Procesar devolución
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['registrar_devolucion'])) {
    $id_venta    = intval($_POST['id_venta'] ?? 0);
    $id_producto = intval($_POST['id_producto'] ?? 0);
    $cantidad    = intval($_POST['cantidad'] ?? 0);
    $motivo      = trim($_POST['motivo'] ?? '');

    if ($id_venta <= 0 || $id_producto <= 0 || $cantidad <= 0 || empty($motivo)) {
        $mensaje = "<div class='alert error'>Todos los campos son obligatorios.</div>";
    } else {
        try {
            $stmtVal = $pdo->prepare("SELECT cantidad FROM Detalle_Ventas WHERE id_ventas = ? AND id_producto = ?");
            $stmtVal->execute([$id_venta, $id_producto]);
            $vendido = (int)$stmtVal->fetchColumn();

            $stmtDev = $pdo->prepare("SELECT COALESCE(SUM(cantidad), 0) FROM Devoluciones WHERE id_venta = ? AND id_producto = ?");
            $stmtDev->execute([$id_venta, $id_producto]);
            $yaDevuelto = (int)$stmtDev->fetchColumn();

            $disponibleDevolver = $vendido - $yaDevuelto;

            if ($disponibleDevolver <= 0) {
                $mensaje = "<div class='alert error'>Este producto ya fue devuelto completamente en esta venta.</div>";
            } elseif ($cantidad > $disponibleDevolver) {
                $mensaje = "<div class='alert error'>Solo puedes devolver {$disponibleDevolver} unidad(es).</div>";
            } else {
                $pdo->beginTransaction();

                $consultaAuditoria = $pdo->prepare(
                    'SELECT dv.precio_unitario, p.nombre, p.stock
                     FROM Detalle_Ventas AS dv
                     INNER JOIN Productos AS p ON p.id_producto = dv.id_producto
                     WHERE dv.id_ventas = :id_venta
                       AND dv.id_producto = :id_producto
                     FOR UPDATE'
                );
                $consultaAuditoria->execute([
                    ':id_venta' => $id_venta,
                    ':id_producto' => $id_producto,
                ]);
                $datosProducto = $consultaAuditoria->fetch(PDO::FETCH_ASSOC);

                if (!$datosProducto) {
                    throw new RuntimeException('No se encontraron los datos del producto vendido.');
                }

                $stockAntes = (int) $datosProducto['stock'];
                $montoDevuelto = round((float) $datosProducto['precio_unitario'] * $cantidad, 2);

                $hoy = date('Y-m-d');
                $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM Devoluciones WHERE DATE(fecha) = ?");
                $stmtCount->execute([$hoy]);
                $numDia = (int)$stmtCount->fetchColumn() + 1;
                $folio = 'DEV-' . date('Ymd') . '-' . str_pad($numDia, 4, '0', STR_PAD_LEFT);

                $stmtIns = $pdo->prepare("
                    INSERT INTO Devoluciones (folio, id_venta, id_producto, cantidad, motivo, fecha, id_funcionario)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?)
                ");
                $idFuncionario = $_SESSION['usuario']['id'] ?? null;
                $stmtIns->execute([$folio, $id_venta, $id_producto, $cantidad, $motivo, $idFuncionario]);
                $idDevolucion = (int) $pdo->lastInsertId();
                if ($idDevolucion <= 0) {
                    $buscarIdDevolucion = $pdo->prepare(
                        'SELECT id_devolucion FROM Devoluciones WHERE folio = :folio'
                    );
                    $buscarIdDevolucion->execute([':folio' => $folio]);
                    $idDevolucion = (int) $buscarIdDevolucion->fetchColumn();
                }
                if ($idDevolucion <= 0) {
                    throw new RuntimeException('No se pudo identificar la devolución registrada.');
                }

                $stmtUpd = $pdo->prepare("UPDATE Productos SET stock = stock + ? WHERE id_producto = ?");
                $stmtUpd->execute([$cantidad, $id_producto]);

                if ($stmtUpd->rowCount() !== 1) {
                    throw new RuntimeException('No se pudo actualizar el stock del producto devuelto.');
                }

                registrarEventoAuditoria(
                    $pdo,
                    'Devoluciones',
                    'creacion',
                    'Devolución registrada',
                    (string) $idDevolucion,
                    [
                        'stock_producto' => $stockAntes,
                    ],
                    [
                        'id_devolucion' => $idDevolucion,
                        'folio' => $folio,
                        'id_venta' => $id_venta,
                        'id_producto' => $id_producto,
                        'producto' => (string) $datosProducto['nombre'],
                        'cantidad' => $cantidad,
                        'motivo' => $motivo,
                        'monto_devuelto' => number_format($montoDevuelto, 2, '.', ''),
                        'stock_producto' => $stockAntes + $cantidad,
                    ]
                );

                $pdo->commit();

                $_SESSION['mensaje_flash'] = "<div class='alert success'>Devolución registrada con éxito. Folio: <strong>{$folio}</strong>. Stock actualizado.</div>";
                header("Location: " . BASE_URL . "/supervisor/devoluciones.php");
                exit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Error al registrar devolución: ' . $e->getMessage());
            $mensaje = "<div class='alert error'>No se pudo registrar la devolución. Intenta nuevamente.</div>";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestionar Devoluciones - MarketPlus</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/estilos.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/marketplus.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/navegacion.css">
    <link rel="stylesheet" href="../css/marketplus-theme.css?v=1">
</head>
<body>

<div class="container">

    <?php echo $mensaje; ?>

    <div class="header dashboard-header">
        <div>
            <p class="text-uppercase text-primary fw-semibold mb-1 small">Panel de operaciones</p>
            <div class="d-flex align-items-center flex-wrap gap-3 mb-1">
                <h2 class="mb-0">Gestionar devoluciones</h2>
                <span class="badge bg-primary rounded-pill fs-6 px-3 py-2">Modo <?php echo $esAdmin ? 'Administrador' : htmlspecialchars(ucfirst($rolActual ?? 'usuario')); ?></span>
            </div>
            <p class="text-muted mb-0">Registra la devolución de un producto de una venta.</p>
        </div>

        <div>
            <a class="mp-btn mp-btn-primary" href="<?php echo BASE_URL; ?>/supervisor/historial_devoluciones.php">Ver historial &rarr;</a>
        </div>
    </div>

    <nav class="d-flex justify-content-start align-items-center mb-3" aria-label="Navegación">
        <div class="mp-nav-group">
            <?php if ($urlDashboard !== null): ?>
                <a href="<?php echo htmlspecialchars($urlDashboard, ENT_QUOTES, 'UTF-8'); ?>" class="mp-btn mp-btn-outline">&larr; Volver al dashboard</a>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars(BASE_URL . '/index.php', ENT_QUOTES, 'UTF-8'); ?>" class="mp-btn mp-btn-primary">&#8962; Inicio</a>
        </div>
    </nav>

    <!-- PASO 1 -->
    <div class="card panel-card">
        <h3>Paso 1: Seleccionar la venta</h3>
        <p class="text-muted">Elige la venta de la cual deseas devolver un producto.</p>

        <form action="" method="GET">
            <div class="field-col-12">
                <label for="venta">Venta</label>
                <select id="venta" name="venta" onchange="this.form.submit()" required>
                    <option value="">-- Seleccione una venta --</option>
                    <?php foreach ($ventasRecientes as $v): ?>
                        <option value="<?php echo $v['id_ventas']; ?>" <?php echo ($ventaSeleccionada == $v['id_ventas']) ? 'selected' : ''; ?>>
                            Venta #<?php echo $v['id_ventas']; ?> 
                            - <?php echo date('d/m/Y H:i', strtotime($v['fecha_hora'])); ?>
                            - $<?php echo number_format($v['total_venta'], 0, ',', '.'); ?>
                            <?php if (!empty($v['cliente_nombre'])): ?>
                                - Cliente: <?php echo htmlspecialchars($v['cliente_nombre'] . ' ' . $v['cliente_apellido']); ?>
                            <?php elseif (!empty($v['func_nombre'])): ?>
                                - Funcionario: <?php echo htmlspecialchars($v['func_nombre']); ?>
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>

    <!-- PASO 2 -->
    <?php if ($ventaSeleccionada > 0 && !empty($productosVenta)): ?>
    <div class="card panel-card">
        <h3>Paso 2: Seleccionar producto y motivo</h3>
        <p class="text-muted">Venta #<?php echo $ventaSeleccionada; ?>. Selecciona producto, cantidad y motivo.</p>

        <form action="" method="POST">
            <input type="hidden" name="id_venta" value="<?php echo $ventaSeleccionada; ?>">

            <div class="form-flex-container">
                <div class="field-col-6">
                    <label for="id_producto">Producto a devolver</label>
                    <select id="id_producto" name="id_producto" required>
                        <option value="">-- Seleccione un producto --</option>
                        <?php foreach ($productosVenta as $p): 
                            $disponibles = $p['cantidad'] - $p['ya_devuelto'];
                        ?>
                            <option value="<?php echo $p['id_producto']; ?>" <?php echo ($disponibles <= 0) ? 'disabled' : ''; ?>>
                                <?php echo htmlspecialchars($p['nombre']); ?> 
                                (Código: <?php echo htmlspecialchars($p['codigo'] ?? 'N/A'); ?>)
                                - Vendidos: <?php echo $p['cantidad']; ?>
                                - Disponibles: <?php echo $disponibles; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-col-6">
                    <label for="cantidad">Cantidad a devolver</label>
                    <input id="cantidad" type="number" name="cantidad" value="1" min="1" required>
                </div>
            </div>

            <div class="field-col-12">
                <label for="motivo">Motivo de la devolución</label>
                <textarea id="motivo" name="motivo" rows="3" placeholder="Ej: Producto defectuoso, talla incorrecta..." required></textarea>
            </div>

            <button type="submit" name="registrar_devolucion" class="btn mt-3">Registrar devolución</button>
        </form>
    </div>
    <?php elseif ($ventaSeleccionada > 0): ?>
    <div class="card panel-card">
        <p class="text-muted text-center p-3 mb-0">No se encontraron productos en esta venta.</p>
    </div>
    <?php endif; ?>

    <!-- VENTAS RECIENTES -->
    <div class="card panel-card">
        <h3>Ventas recientes</h3>
        <p class="text-muted">Vista general de las últimas ventas registradas.</p>

        <?php if (empty($ventasRecientes)): ?>
            <p class="text-muted text-center p-3 mb-0">No hay ventas registradas aún.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Venta #</th>
                            <th>Fecha</th>
                            <th>Cliente / Funcionario</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ventasRecientes as $v): ?>
                            <tr>
                                <td><strong class="text-primary">#<?php echo $v['id_ventas']; ?></strong></td>
                                <td><?php echo date('d/m/Y H:i', strtotime($v['fecha_hora'])); ?></td>
                                <td>
                                    <?php 
                                    if (!empty($v['cliente_nombre'])) {
                                        echo htmlspecialchars($v['cliente_nombre'] . ' ' . $v['cliente_apellido']);
                                    } elseif (!empty($v['func_nombre'])) {
                                        echo 'Funcionario: ' . htmlspecialchars($v['func_nombre']);
                                    } else {
                                        echo '<em class="text-muted">Sin asignar</em>';
                                    }
                                    ?>
                                </td>
                                <td>$<?php echo number_format($v['total_venta'], 0, ',', '.'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

</div>

</body>
</html>