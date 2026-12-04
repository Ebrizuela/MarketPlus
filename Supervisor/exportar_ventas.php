<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/conexion.php';

requerirRol(['administrador', 'supervisor']);

$pdo = conectar();

$f_vendedor = is_scalar($_GET['vendedor'] ?? null) ? (string) $_GET['vendedor'] : '';
$f_cliente = is_scalar($_GET['cliente'] ?? null) ? (string) $_GET['cliente'] : '';
$f_producto = is_scalar($_GET['producto'] ?? null) ? (string) $_GET['producto'] : '';
$f_desde = is_scalar($_GET['fecha_desde'] ?? null) ? (string) $_GET['fecha_desde'] : '';
$f_hasta = is_scalar($_GET['fecha_hasta'] ?? null) ? (string) $_GET['fecha_hasta'] : '';

$sql = "SELECT
            v.id_ventas,
            MAX(v.fecha_hora) AS fecha_hora,
            MAX(COALESCE(
                NULLIF(TRIM(CONCAT(TRIM(f.nombre), ' ', TRIM(COALESCE(f.apellido, '')))), ''),
                'Sin vendedor'
            )) AS vendedor,
            MAX(COALESCE(
                NULLIF(TRIM(CONCAT(TRIM(c.nombre), ' ', TRIM(COALESCE(c.apellidos, '')))), ''),
                'Sin cliente'
            )) AS cliente,
            GROUP_CONCAT(CONCAT(p.nombre, ' (x', dv.cantidad, ')') SEPARATOR ', ') AS producto,
            SUM(dv.cantidad) AS cantidad,
            AVG(dv.precio_unitario) AS precio_unitario,
            SUM(dv.subtotal) AS subtotal
        FROM Ventas AS v
        LEFT JOIN funcionarios AS f ON f.id_funcionario = v.id_funcionario
        LEFT JOIN Clientes AS c ON c.id_cliente = v.id_cliente
        INNER JOIN Detalle_Ventas AS dv ON dv.id_ventas = v.id_ventas
        INNER JOIN Productos AS p ON p.id_producto = dv.id_producto
        WHERE 1 = 1";

$params = [];

if ($f_vendedor !== '') {
    $sql .= " AND TRIM(CONCAT(TRIM(f.nombre), ' ', TRIM(COALESCE(f.apellido, '')))) = :vendedor";
    $params[':vendedor'] = $f_vendedor;
}

if ($f_cliente !== '') {
    $sql .= " AND TRIM(CONCAT(TRIM(c.nombre), ' ', TRIM(COALESCE(c.apellidos, '')))) = :cliente";
    $params[':cliente'] = $f_cliente;
}

if ($f_producto !== '') {
    $sql .= " AND p.id_producto = :producto";
    $params[':producto'] = $f_producto;
}

if ($f_desde !== '') {
    $sql .= " AND DATE(v.fecha_hora) >= :desde";
    $params[':desde'] = $f_desde;
}

if ($f_hasta !== '') {
    $sql .= " AND DATE(v.fecha_hora) <= :hasta";
    $params[':hasta'] = $f_hasta;
}

$sql .= " GROUP BY v.id_ventas ORDER BY v.id_ventas ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$encabezados = [
    'ID Venta',
    'Fecha y Hora',
    'Vendedor',
    'Cliente',
    'Productos',
    'Cantidad',
    'Precio Unitario',
    'Subtotal',
];
$filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
$escaparXml = static function ($valor): string {
    $valor = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $valor);
    if ($valor === null) {
        throw new RuntimeException('No fue posible preparar un valor para el archivo Excel.');
    }

    return htmlspecialchars($valor, ENT_XML1 | ENT_QUOTES, 'UTF-8');
};
$crearCelda = static function (string $referencia, $valor, int $estilo, bool $numerica = false) use ($escaparXml): string {
    if ($numerica) {
        if (!is_numeric($valor)) {
            throw new RuntimeException('El reporte contiene un valor numérico inválido.');
        }

        return '<c r="' . $referencia . '" s="' . $estilo . '"><v>' . $valor . '</v></c>';
    }

    return '<c r="' . $referencia . '" s="' . $estilo . '" t="inlineStr"><is><t xml:space="preserve">'
        . $escaparXml($valor)
        . '</t></is></c>';
};

$filasHoja = '<row r="1" ht="32" customHeight="1">';
foreach ($encabezados as $indice => $encabezado) {
    $filasHoja .= $crearCelda(chr(65 + $indice) . '1', $encabezado, 1);
}
$filasHoja .= '</row>';

foreach ($filas as $indice => $fila) {
    $numeroFila = $indice + 2;
    $estiloTexto = $numeroFila % 2 === 0 ? 2 : 3;
    $estiloMoneda = $numeroFila % 2 === 0 ? 4 : 5;
    $filasHoja .= '<row r="' . $numeroFila . '" ht="24" customHeight="1">'
        . $crearCelda('A' . $numeroFila, $fila['id_ventas'], $estiloTexto, true)
        . $crearCelda('B' . $numeroFila, $fila['fecha_hora'], $estiloTexto)
        . $crearCelda('C' . $numeroFila, $fila['vendedor'], $estiloTexto)
        . $crearCelda('D' . $numeroFila, $fila['cliente'], $estiloTexto)
        . $crearCelda('E' . $numeroFila, $fila['producto'], $estiloTexto)
        . $crearCelda('F' . $numeroFila, $fila['cantidad'], $estiloTexto, true)
        . $crearCelda('G' . $numeroFila, $fila['precio_unitario'], $estiloMoneda, true)
        . $crearCelda('H' . $numeroFila, $fila['subtotal'], $estiloMoneda, true)
        . '</row>';
}

$ultimaFila = count($filas) + 1;
$archivosXlsx = [
    '[Content_Types].xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
    <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>
XML,
    '_rels/.rels' => <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML,
    'xl/workbook.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <sheets><sheet name="Ventas" sheetId="1" r:id="rId1"/></sheets>
</workbook>
XML,
    'xl/_rels/workbook.xml.rels' => <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>
XML,
    'xl/styles.xml' => <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
    <numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0.00"/></numFmts>
    <fonts count="2">
        <font><sz val="11"/><color rgb="FF1E293B"/><name val="Calibri"/></font>
        <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
    </fonts>
    <fills count="4">
        <fill><patternFill patternType="none"/></fill>
        <fill><patternFill patternType="gray125"/></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FF0F2942"/><bgColor indexed="64"/></patternFill></fill>
        <fill><patternFill patternType="solid"><fgColor rgb="FFF4F6F5"/><bgColor indexed="64"/></patternFill></fill>
    </fills>
    <borders count="2">
        <border><left/><right/><top/><bottom/><diagonal/></border>
        <border><left/><right/><top/><bottom style="hair"><color rgb="FFD9E2F0"/></bottom><diagonal/></border>
    </borders>
    <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
    <cellXfs count="6">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
        <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
        <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
        <xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
        <xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
        <xf numFmtId="164" fontId="0" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>
    </cellXfs>
    <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML,
    'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<dimension ref="A1:H' . $ultimaFila . '"/>'
        . '<sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="21"/>'
        . '<cols>'
        . '<col min="1" max="1" width="12" customWidth="1"/>'
        . '<col min="2" max="2" width="21" customWidth="1"/>'
        . '<col min="3" max="4" width="28" customWidth="1"/>'
        . '<col min="5" max="5" width="58" customWidth="1"/>'
        . '<col min="6" max="6" width="12" customWidth="1"/>'
        . '<col min="7" max="8" width="20" customWidth="1"/>'
        . '</cols>'
        . '<sheetData>' . $filasHoja . '</sheetData>'
        . '<autoFilter ref="A1:H' . $ultimaFila . '"/>'
        . '<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
        . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>',
];

$archivoTemporal = tempnam(sys_get_temp_dir(), 'reporte_ventas_');
if ($archivoTemporal === false) {
    throw new RuntimeException('No fue posible crear el archivo Excel temporal.');
}

$rutaXlsxTemporal = $archivoTemporal . '.zip';
if (!rename($archivoTemporal, $rutaXlsxTemporal)) {
    unlink($archivoTemporal);
    throw new RuntimeException('No fue posible preparar el archivo Excel temporal.');
}

register_shutdown_function(static function () use ($rutaXlsxTemporal): void {
    if (is_file($rutaXlsxTemporal)) {
        unlink($rutaXlsxTemporal);
    }
});

if (!unlink($rutaXlsxTemporal)) {
    throw new RuntimeException('No fue posible inicializar el archivo Excel temporal.');
}

$xlsx = new PharData($rutaXlsxTemporal, 0, null, Phar::ZIP);
foreach ($archivosXlsx as $ruta => $contenido) {
    $xlsx->addFromString($ruta, $contenido);
}
unset($xlsx);

while (ob_get_level() > 0) {
    ob_clean();
    if (!ob_end_clean()) {
        break;
    }
}

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="reporte_ventas.xlsx"');
header('Content-Length: ' . filesize($rutaXlsxTemporal));

if (readfile($rutaXlsxTemporal) === false) {
    throw new RuntimeException('No fue posible enviar el archivo Excel.');
}
exit;
