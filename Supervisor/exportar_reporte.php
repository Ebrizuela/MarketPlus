<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/conexion.php';

requerirRol(['supervisor']);

function protegerCeldaHojaCalculo(string $valor): string
{
    return preg_match('/^[\x00-\x20]*[=+\-@]/', $valor) === 1
        ? "'" . $valor
        : $valor;
}

function escaparExcel(string $valor): string
{
    return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$estado = $_GET['estado'] ?? 'todos';
$busqueda = $_GET['busqueda'] ?? '';

if (
    !is_string($estado)
    || !in_array($estado, ['todos', 'activo', 'inactivo'], true)
    || !is_string($busqueda)
) {
    http_response_code(400);
    exit('Los filtros del reporte no son válidos.');
}

$busqueda = trim($busqueda);
if (strlen($busqueda) > 200) {
    http_response_code(400);
    exit('El texto de búsqueda no puede superar los 200 caracteres.');
}

$sql = "SELECT
            p.id_producto,
            p.codigo,
            p.nombre AS producto,
            c.nombre AS categoria,
            p.precio,
            p.stock,
            p.activo
        FROM Productos p
        LEFT JOIN Categorias c ON p.id_categorias = c.id_categorias";
$condiciones = [];
$parametros = [];

if ($estado !== 'todos') {
    $condiciones[] = 'p.activo = :activo';
    $parametros[':activo'] = $estado === 'activo' ? 1 : 0;
}

if ($busqueda !== '') {
    $condiciones[] = "CONCAT_WS(
        ' ',
        NULLIF(TRIM(p.codigo), ''),
        NULLIF(TRIM(p.nombre), ''),
        NULLIF(TRIM(c.nombre), ''),
        NULLIF(TRIM(p.descripcion), '')
    ) LIKE :busqueda ESCAPE '!'";
    $busquedaLiteral = strtr($busqueda, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $termino = '%' . $busquedaLiteral . '%';
    $parametros[':busqueda'] = $termino;
}

if ($condiciones) {
    $sql .= ' WHERE ' . implode(' AND ', $condiciones);
}
$sql .= ' ORDER BY p.id_producto ASC';

try {
    $pdo = conectar();
    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);
    $productos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Error al generar reporte de productos: ' . $e->getMessage());
    http_response_code(500);
    exit('No se pudo generar el reporte de productos.');
}

header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment; filename="Reporte_Stock_Precios_' . date('Y-m-d_H-i') . '.xls"');
header('Pragma: no-cache');
header('Expires: 0');

$totalActivos = 0;
foreach ($productos as $item) {
    if ((int) $item['activo'] === 1) {
        $totalActivos++;
    }
}

echo "\xEF\xBB\xBF";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte de Stock y Precios</title>
</head>
<body>
    <table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;font-family:Calibri,Arial,sans-serif;color:#24364b;width:100%;">
        <tr>
            <td colspan="7" style="background-color:#153b73;color:#ffffff;font-size:20pt;font-weight:bold;padding:18px 14px;">
                REPORTE DE INVENTARIO Y PRECIOS
            </td>
        </tr>
        <tr>
            <td colspan="7" style="background-color:#eaf1f8;color:#52677f;font-size:10pt;padding:9px 14px;">
                MarketPlus&nbsp;&nbsp;|&nbsp;&nbsp;Generado el <?= date('d/m/Y H:i') ?>
                &nbsp;&nbsp;|&nbsp;&nbsp;Productos: <?= count($productos) ?>
                &nbsp;&nbsp;|&nbsp;&nbsp;Activos: <?= $totalActivos ?>
                &nbsp;&nbsp;|&nbsp;&nbsp;Inactivos: <?= count($productos) - $totalActivos ?>
            </td>
        </tr>
        <tr>
            <td colspan="7" style="height:12px;font-size:1pt;">&nbsp;</td>
        </tr>
        <tr style="background-color:#1769aa;color:#ffffff;font-weight:bold;">
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:center;width:75px;">ID</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:left;width:150px;">Código</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:left;width:340px;">Producto</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:left;width:230px;">Categoría</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:right;width:140px;">Precio</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:center;width:110px;">Stock</th>
            <th style="border:1px solid #d5e2f2;padding:10px;text-align:center;width:120px;">Estado</th>
        </tr>
        <?php if ($productos): ?>
            <?php foreach ($productos as $indice => $item): ?>
                <?php
                $activo = (int) $item['activo'] === 1;
                $fondoFila = $indice % 2 === 0 ? '#ffffff' : '#f3f7fb';
                $fondoEstado = $activo ? '#e1f3e7' : '#fde8e7';
                $colorEstado = $activo ? '#17653a' : '#963b35';
                ?>
                <tr style="background-color:<?= $fondoFila ?>;">
                    <td style="border:1px solid #dce5ef;padding:9px;text-align:center;"><?= (int) $item['id_producto'] ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;mso-number-format:'\@';"><?= escaparExcel(protegerCeldaHojaCalculo((string) ($item['codigo'] ?? ''))) ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;mso-number-format:'\@';font-weight:bold;"><?= escaparExcel(protegerCeldaHojaCalculo((string) $item['producto'])) ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;mso-number-format:'\@';"><?= escaparExcel(protegerCeldaHojaCalculo((string) ($item['categoria'] ?? 'Sin categoría'))) ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;text-align:right;white-space:nowrap;mso-number-format:'$ #,##0';"><?= (int) $item['precio'] ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;text-align:center;"><?= (int) $item['stock'] ?></td>
                    <td style="border:1px solid #dce5ef;padding:9px;text-align:center;background-color:<?= $fondoEstado ?>;color:<?= $colorEstado ?>;font-weight:bold;">
                        <?= $activo ? 'ACTIVO' : 'INACTIVO' ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr>
                <td colspan="7" style="border:1px solid #dce5ef;padding:18px;text-align:center;color:#64748b;">
                    No hay productos que coincidan con los filtros seleccionados.
                </td>
            </tr>
        <?php endif; ?>
        <tr>
            <td colspan="7" style="padding:10px 4px;color:#64748b;font-size:9pt;">
                Filtro de estado: <?= escaparExcel(ucfirst($estado)) ?>
                <?php if ($busqueda !== ''): ?>
                    &nbsp;&nbsp;|&nbsp;&nbsp;Búsqueda: <?= escaparExcel($busqueda) ?>
                <?php endif; ?>
            </td>
        </tr>
    </table>
</body>
</html>
