<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../funciones/conexion.php';
require_once __DIR__ . '/../funciones/auditoria_helper.php';

try {
    $pdo = conectar();

    registrarEventoAuditoria(
        $pdo,
        'Autenticacion',
        'logout',
        'Sesión cerrada por el usuario'
    );
} catch (Throwable $error) {
    error_log('No se pudo registrar el cierre de sesión: ' . $error->getMessage());
}

cerrarSesion();