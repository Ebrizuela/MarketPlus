
<?php

require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../funciones/productos_funciones.php';

header('Content-Type: application/json; charset=utf-8');

<<<<<<< Updated upstream
function responder(int $estado, ?bool $existe, string $mensaje): void {
    http_response_code($estado);

    echo json_encode([
        'existe' => $existe,
        'mensaje' => $mensaje
    ], JSON_UNESCAPED_UNICODE);

=======
$rolActual = strtolower((string) ($_SESSION['usuario']['rol'] ?? ''));

if (!estaLogueado() || !in_array($rolActual, ['administrador', 'supervisor'], true)) {
    http_response_code(403);
    echo json_encode([
        'existe' => null,
        'mensaje' => 'No tienes permisos para verificar códigos.'
    ]);
>>>>>>> Stashed changes
    exit();
}

// Verificar autenticación y permisos.
if (!estaLogueado() || !esAdmin()) {
    responder(
        403,
        null,
        'No tienes permisos para validar códigos de producto.'
    );
}

// Validar código recibido.
$codigo = trim($_GET['codigo'] ?? '');

if ($codigo === '') {
    responder(400, null, 'El código del producto es obligatorio.');
}

try {
    $pdo = conectar();

    $existe = codigoProductoExiste($pdo, $codigo);

    if ($existe) {
        responder(
            200,
            true,
            'El código ingresado ya existe. Ingrese un código único.'
        );
    }

    responder(200, false, 'Código disponible.');

} catch (PDOException $e) {

    error_log(
        '[Verificar código] Error de base de datos: ' . $e->getMessage()
    );

    responder(
        503,
        null,
        'No fue posible verificar el código. Inténtalo nuevamente.'
    );

} catch (Throwable $e) {

    error_log(
        '[Verificar código] Error inesperado: ' . $e->getMessage()
    );

    responder(
        500,
        null,
        'Ocurrió un error al verificar el código.'
    );
}
