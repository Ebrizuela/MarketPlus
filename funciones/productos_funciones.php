
<?php

function asegurarIndiceUnicoCodigoProducto(PDO $pdo): void {
    $stmt = $pdo->query(
        "SHOW INDEX FROM Productos
         WHERE Key_name = 'uq_productos_codigo'"
    );

    $indice = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($indice) {
        if ((int)$indice['Non_unique'] !== 0 ||
            $indice['Column_name'] !== 'codigo') {
            throw new RuntimeException(
                'El índice uq_productos_codigo no tiene la configuración esperada.'
            );
        }

        return;
    }

    // Crear protección de unicidad en la base de datos.
    $pdo->exec(
        "ALTER TABLE Productos
         ADD UNIQUE KEY uq_productos_codigo (codigo)"
    );
}

function codigoProductoExiste(
    PDO $pdo,
    string $codigo,
    ?int $excluirId = null
): bool {

    $codigo = trim($codigo);

    if ($codigo === '') {
        return false;
    }

    // Incluye productos activos e inactivos.
    $sql = "SELECT COUNT(*)
            FROM Productos
            WHERE LOWER(TRIM(codigo)) = LOWER(TRIM(?))";

    $parametros = [$codigo];

    if ($excluirId !== null) {
        $sql .= " AND id_producto <> ?";
        $parametros[] = $excluirId;
    }

    // Los errores de BD se propagan: nunca se consideran
    // automáticamente como códigos disponibles.
    $stmt = $pdo->prepare($sql);
    $stmt->execute($parametros);

    return (int)$stmt->fetchColumn() > 0;
}

function auditarIntentoProducto(
    PDO $pdo,
    string $codigo,
    string $resultado,
    string $detalle = ''
): void {

    try {
        $usuarioId = $_SESSION['usuario']['id'] ?? null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $userAgent = substr(
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            0,
            255
        );

        $detalles = json_encode([
            'codigo' => $codigo,
            'resultado' => $resultado,
            'detalle' => $detalle
        ], JSON_UNESCAPED_UNICODE);

        $stmt = $pdo->prepare(
            "INSERT INTO auditoria
            (usuario_id, accion, detalles, ip, user_agent, fecha)
            VALUES (?, ?, ?, ?, ?, NOW())"
        );

        $stmt->execute([
            $usuarioId,
            'producto_creacion',
            $detalles,
            $ip,
            $userAgent
        ]);

    } catch (PDOException $e) {
        error_log(
            'No se pudo auditar el intento de creación de producto: '
            . $e->getMessage()
        );
    }
}
