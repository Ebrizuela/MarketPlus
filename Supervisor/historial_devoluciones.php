<?php
ob_start();
session_start();

require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../includes/auth.php';
$pdo = conectar();

requerirRol(['administrador', 'supervisor', 'vendedor']);

$esAdmin = esAdmin();
$rolActual = $_SESSION['usuario']['rol'] ?? null;
$urlDashboard = null;
if ($rolActual === 'administrador') {
    $urlDashboard = BASE_URL . '/administrador/index.php';
} elseif ($rolActual === 'supervisor') {
    $urlDashboard = BASE_URL . '/Supervisor/index.php';
}

$devoluciones = [];
try {
    $sql = "SELECT d.id_devolucion, d.folio, d.cantidad, d.motivo, d.fecha,
                   p.nombre AS producto, p.codigo,
                   v.id_ventas,
                   f.nombre AS func_nombre, f.apellido AS func_apellido
            FROM Devoluciones d
            LEFT JOIN Productos p ON d.id_producto = p.id_producto
            LEFT JOIN Ventas v ON d.id_venta = v.id_ventas
            LEFT JOIN funcionarios f ON d.id_funcionario = f.id_funcionario
            ORDER BY d.fecha DESC";
    $stmt = $pdo->query($sql);
    if ($stmt) {
        $devoluciones = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    $devoluciones = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial de Devoluciones - MarketPlus</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/estilos.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/marketplus.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/css/navegacion.css">
    <link rel="stylesheet" href="../css/marketplus-theme.css?v=1">
</head>
<body>

<div class="container">

    <div class="header dashboard-header">
        <div>
            <p class="text-uppercase text-primary fw-semibold mb-1 small">Panel de operaciones</p>
            <div class="d-flex align-items-center flex-wrap gap-3 mb-1">
                <h2 class="mb-0">Historial de devoluciones</h2>
                <span class="badge bg-primary rounded-pill fs-6 px-3 py-2">Modo <?php echo $esAdmin ? 'Administrador' : htmlspecialchars(ucfirst($rolActual ?? 'usuario')); ?></span>
            </div>
            <p class="text-muted mb-0">Consulta las devoluciones registradas en MarketPlus.</p>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <a class="mp-btn mp-btn-primary" href="<?php echo BASE_URL; ?>/supervisor/devoluciones.php">&larr; Registrar devolución</a>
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

    <div class="card panel-card">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
            <div>
                <h3>Devoluciones registradas</h3>
                <p class="text-muted">Detalle de los movimientos de devolución registrados.</p>
            </div>
            <span class="badge bg-primary-subtle text-primary rounded-pill px-3 py-2"><?php echo count($devoluciones); ?> registro<?php echo count($devoluciones) === 1 ? '' : 's'; ?></span>
        </div>

        <?php if (empty($devoluciones)): ?>
            <p class="alert alert-light text-center mb-0">Aún no hay devoluciones registradas. Cuando registres una devolución, aparecerá aquí.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th>Folio</th>
                            <th>Venta</th>
                            <th>Producto</th>
                            <th>Cantidad</th>
                            <th>Motivo</th>
                            <th>Registró</th>
                            <th>Fecha</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($devoluciones as $d): ?>
                        <tr>
                            <td><span class="badge bg-primary-subtle text-primary"><?php echo htmlspecialchars($d['folio']); ?></span></td>
                            <td><strong>#<?php echo (int)$d['id_ventas']; ?></strong></td>
                            <td>
                                <strong><?php echo htmlspecialchars($d['producto'] ?? 'Producto eliminado'); ?></strong>
                                <?php if (!empty($d['codigo'])): ?>
                                    <br><small class="text-muted">Código: <?php echo htmlspecialchars($d['codigo']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-success-subtle text-success"><?php echo (int)$d['cantidad']; ?></span></td>
                            <td><?php echo htmlspecialchars($d['motivo']); ?></td>
                            <td>
                                <?php 
                                if (!empty($d['func_nombre'])) {
                                    echo htmlspecialchars($d['func_nombre'] . ' ' . $d['func_apellido']);
                                } else {
                                    echo '<em class="text-muted">N/A</em>';
                                }
                                ?>
                            </td>
                            <td class="text-muted text-nowrap"><?php echo date('d/m/Y H:i', strtotime($d['fecha'])); ?></td>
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