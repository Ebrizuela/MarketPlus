<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../funciones/imagenes_productos.php';

requerirRol(['supervisor']);

try {
    $pdo = conectar();
    $stmt = $pdo->query(
        "SELECT
            p.id_producto,
            p.codigo,
            p.nombre AS producto,
            p.descripcion,
            p.imagen,
            p.precio,
            p.stock,
            p.activo,
            c.nombre AS categoria
         FROM Productos p
         LEFT JOIN Categorias c ON p.id_categorias = c.id_categorias
         ORDER BY p.id_producto ASC"
    );
    $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Error al consultar productos para supervisión: ' . $e->getMessage());
    http_response_code(500);
    exit('No se pudo cargar el listado de productos.');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supervisión - Productos</title>
    <link rel="stylesheet" href="../css/supervisor_productos.css?v=20261204-images">
</head>
<body class="supervisor-page">
    <div class="container">
        <a href="../Supervisor/index.php" class="btn-back" aria-label="Volver al dashboard">
            <span aria-hidden="true">&larr;</span> Volver
        </a>
        <header class="main-header">
            <div>
                <h1>Control de Inventario y Precios</h1>
                <p class="subtitle">Módulo de Supervisión de Productos</p>
            </div>
            <div class="user-role">
                <span>Rol: <strong>Supervisor</strong></span>
            </div>
        </header>

        <section class="toolbar">
            <div class="filters">
                <div class="search-box">
                    <label class="filter-label" for="searchInput">Buscar productos</label>
                    <input type="search" id="searchInput" placeholder="Código, producto, categoría o descripción...">
                </div>
                <div class="state-filter">
                    <label class="filter-label" for="estadoFilter">Estado</label>
                    <select id="estadoFilter">
                        <option value="todos">Todos</option>
                        <option value="activo">Activos</option>
                        <option value="inactivo">Inactivos</option>
                    </select>
                </div>
            </div>
            <div class="actions">
                <a id="exportarReporte" href="exportar_reporte.php" class="btn btn-export">
                    ⬇ Generar Reporte Stock/Precios
                </a>
            </div>
        </section>

        <main class="table-container">
            <table class="data-table" id="tablaProductos">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Imagen</th>
                        <th>Código / Producto</th>
                        <th>Categoría</th>
                        <th>Descripción</th>
                        <th>Precio Unitario</th>
                        <th>Stock Actual</th>
                        <th>Estado</th>
                    </tr>
                </thead>
                <tbody id="productosBody">
                    <?php if (!empty($productos)): ?>
                        <?php foreach ($productos as $item): ?>
                            <?php $estado = (int) $item['activo'] === 1 ? 'activo' : 'inactivo'; ?>
                            <?php
                            $imagenProducto = obtenerImagenProducto($item, dirname(__DIR__));
                            $textoBusqueda = implode(' ', array_filter([
                                trim((string) ($item['codigo'] ?? '')),
                                trim((string) $item['producto']),
                                trim((string) ($item['categoria'] ?? '')),
                                trim((string) ($item['descripcion'] ?? '')),
                            ], 'strlen'));
                            ?>
                            <tr
                                data-estado="<?= $estado ?>"
                                data-search="<?= htmlspecialchars($textoBusqueda, ENT_QUOTES, 'UTF-8') ?>"
                            >
                                <td><?= (int) $item['id_producto'] ?></td>
                                <td class="product-image-cell">
                                    <?php if ($imagenProducto !== null): ?>
                                        <img
                                            src="<?= htmlspecialchars($imagenProducto, ENT_QUOTES, 'UTF-8') ?>"
                                            alt="Imagen de <?= htmlspecialchars($item['producto'], ENT_QUOTES, 'UTF-8') ?>"
                                            loading="lazy"
                                        >
                                    <?php else: ?>
                                        <span class="image-unavailable">Sin imagen</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($item['codigo'])): ?>
                                        <span class="product-code"><?= htmlspecialchars($item['codigo'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                    <strong><?= htmlspecialchars($item['producto'], ENT_QUOTES, 'UTF-8') ?></strong>
                                </td>
                                <td><?= htmlspecialchars($item['categoria'] ?? 'Sin categoría', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars($item['descripcion'] ?? 'Sin descripción', ENT_QUOTES, 'UTF-8') ?></td>
                                <td>$<?= number_format((float) $item['precio'], 0, ',', '.') ?></td>
                                <td><?= (int) $item['stock'] ?></td>
                                <td>
                                    <span class="badge <?= $estado === 'activo' ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $estado === 'activo' ? 'Activo' : 'Inactivo' ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="empty-msg">No existen productos registrados en la base de datos.</td>
                        </tr>
                    <?php endif; ?>
                    <tr id="noResults" hidden>
                        <td colspan="8" class="empty-msg">No hay productos que coincidan con los filtros seleccionados.</td>
                    </tr>
                </tbody>
            </table>
        </main>
    </div>

    <script src="../js/supervisor_productos.js?v=20261204"></script>
</body>
</html>
