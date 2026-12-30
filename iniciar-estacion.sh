#!/bin/sh
set -eu

if [ "${IOT_SIMULACION_AUTOMATICA:-0}" = "1" ]; then
    php /opt/estacion/simulador.php &
fi

exec apache2-foreground
