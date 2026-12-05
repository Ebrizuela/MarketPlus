<?php
require_once __DIR__ . '/../includes/auth.php';
requerirRol(['vendedor']);

require_once __DIR__ . '/../funciones/imagenes_productos.php';
require_once __DIR__ . '/../funciones/conexion.php';

$busqueda = isset($_GET['busqueda']) && is_string($_GET['busqueda'])
    ? trim($_GET['busqueda'])
    : '';
$pdo = conectar();

$sql = 'SELECT
            p.id_producto,
            p.codigo,
            p.nombre AS producto_nombre,
            p.descripcion,
            p.precio,
            p.stock,
            p.imagen,
            c.nombre AS categoria_nombre
        FROM Productos p
        INNER JOIN Categorias c ON p.id_categorias = c.id_categorias
        WHERE p.activo = 1';
$params = [];

if ($busqueda !== '') {
    $sql .= ' AND (
        p.nombre LIKE :nombre
        OR p.codigo LIKE :codigo
        OR c.nombre LIKE :categoria
    )';
    $termino = '%' . $busqueda . '%';
    $params = [
        ':nombre' => $termino,
        ':codigo' => $termino,
        ':categoria' => $termino,
    ];
}

$sql .= ' ORDER BY p.nombre ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consulta de Productos</title>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/css/visualizacion_productos.css?v=<?php echo (int) filemtime(__DIR__ . '/../css/visualizacion_productos.css'); ?>">
    <script src="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/js/visualizacion_productos.js?v=<?php echo (int) filemtime(__DIR__ . '/../js/visualizacion_productos.js'); ?>" defer></script>
</head>
<body>
    <main class="container">
        <header class="header">
            <div class="header-content">
                <h1>Consulta de Productos</h1>
                <p>Panel de consulta rápida para vendedores</p>
            </div>
            <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/vendedor/dashboard.php" class="btn-back">← Volver</a>
        </header>

        <section class="search-card" aria-label="Buscar productos">
            <form method="GET" class="search-form" role="search">
                <label class="sr-only" for="searchInput">Buscar por código, nombre o categoría</label>
                <input
                    type="search"
                    name="busqueda"
                    id="searchInput"
                    class="search-input"
                    placeholder="Buscar por código, nombre o categoría..."
                    value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>"
                >
                <button type="submit" class="btn-search">Buscar</button>
                <?php if ($busqueda !== ''): ?>
                    <a href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/vendedor/visualizacion_productos.php" class="btn-clear">Limpiar</a>
                <?php endif; ?>
            </form>
        </section>

        <div class="table-card">
            <table id="tablaProductos">
                <thead>
                    <tr>
                        <th scope="col">Imagen</th>
                        <th scope="col">Código</th>
                        <th scope="col">Nombre</th>
                        <th scope="col">Categoría</th>
                        <th scope="col">Descripción</th>
                        <th scope="col">Precio</th>
                        <th scope="col">Stock disponible</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($productos): ?>
                        <?php foreach ($productos as $producto): ?>
                            <?php
                            $stock = (int) $producto['stock'];
                            if ($stock === 0) {
                                $stockClass = 'stock-out';
                                $stockText = 'Agotado (0)';
                            } elseif ($stock <= 5) {
                                $stockClass = 'stock-low';
                                $stockText = "Bajo ({$stock})";
                            } else {
                                $stockClass = 'stock-ok';
                                $stockText = "Disponibles ({$stock})";
                            }
                            $nombre = (string) $producto['producto_nombre'];
                            $codigo = (string) ($producto['codigo'] ?? '');
                            $categoria = (string) $producto['categoria_nombre'];
                            $imagen = obtenerImagenProducto($producto, dirname(__DIR__));
                            $terminosBusqueda = implode(' ', [$nombre, $codigo, $categoria]);
                            ?>
                            <tr data-search="<?php echo htmlspecialchars($terminosBusqueda, ENT_QUOTES, 'UTF-8'); ?>">
                                <td class="product-image-cell">
                                    <?php if ($imagen !== null): ?>
                                        <img
                                            class="product-image"
                                            src="<?php echo htmlspecialchars($imagen, ENT_QUOTES, 'UTF-8'); ?>"
                                            alt="<?php echo htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8'); ?>"
                                            loading="lazy"
                                            decoding="async"
                                        >
                                    <?php else: ?>
                                        <span class="image-fallback" role="img" aria-label="Imagen no disponible">Imagen no disponible</span>
                                    <?php endif; ?>
                                    <?php if ($imagen !== null): ?>
                                        <span class="image-fallback" role="img" aria-label="Imagen no disponible" hidden>Imagen no disponible</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge-codigo"><?php echo htmlspecialchars($codigo !== '' ? $codigo : 'Sin código', ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><span class="text-nombre"><?php echo htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><span class="badge-categoria"><?php echo htmlspecialchars($categoria, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><div class="text-descripcion"><?php echo htmlspecialchars((string) ($producto['descripcion'] ?: 'Sin descripción'), ENT_QUOTES, 'UTF-8'); ?></div></td>
                                <td><span class="badge-precio">$<?php echo number_format((float) $producto['precio'], 0, ',', '.'); ?></span></td>
                                <td><span class="stock-tag <?php echo $stockClass; ?>"><?php echo htmlspecialchars($stockText, ENT_QUOTES, 'UTF-8'); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="empty-state">No se encontraron productos activos que coincidan con la búsqueda.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>
</html>
