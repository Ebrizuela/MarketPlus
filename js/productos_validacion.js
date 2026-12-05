
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {

        var input = document.getElementById('codigo_producto');
        var boton = document.getElementById('btn_guardar_producto');
        var aviso = document.getElementById('codigo_producto_aviso');

        if (!input || !boton || !aviso) {
            return;
        }

        var endpoint = input.dataset.endpoint || 'verificar_codigo.php';
        var temporizador = null;
        var codigoValidado = '';
        var disponible = false;

        function bloquear(mensaje) {
            disponible = false;
            boton.disabled = true;
            aviso.textContent = mensaje;
            aviso.style.color = '#dc2626';
        }

        function validar() {
            var codigo = input.value.trim();

            codigoValidado = '';
            bloquear('Verificando disponibilidad...');

            if (codigo === '') {
                bloquear('El código es obligatorio.');
                return;
            }

            fetch(endpoint + '?codigo=' + encodeURIComponent(codigo), {
                headers: { 'Accept': 'application/json' }
            })
            .then(function (respuesta) {
                if (!respuesta.ok) {
                    throw new Error('No se pudo verificar el código.');
                }
                return respuesta.json();
            })
            .then(function (data) {
                if (input.value.trim() !== codigo) return;

                if (data.existe === true) {
                    bloquear('El código ingresado ya existe. Ingrese un código único.');
                } else if (data.existe === false) {
                    disponible = true;
                    codigoValidado = codigo;
                    boton.disabled = false;
                    aviso.textContent = 'Código disponible.';
                    aviso.style.color = '#16a34a';
                } else {
                    bloquear('No fue posible verificar el código.');
                }
            })
            .catch(function () {
                bloquear('Error de conexión. Intente nuevamente.');
            });
        }

        input.addEventListener('input', function () {
            clearTimeout(temporizador);
            bloquear('Pendiente de verificación...');
            temporizador = setTimeout(validar, 350);
        });

        input.addEventListener('blur', function () {
            clearTimeout(temporizador);
            validar();
        });

        if (input.form) {
            input.form.addEventListener('submit', function (evento) {
                if (!disponible ||
                    codigoValidado !== input.value.trim()) {
                    evento.preventDefault();
                    validar();
                }
            });
        }
    });
})();
