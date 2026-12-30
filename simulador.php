<?php
declare(strict_types=1);

// Este proceso corre en el mismo contenedor que Apache. El POST permanece en loopback.
$clave = getenv('IOT_API_KEY');
if ($clave === false || $clave === '') {
    fwrite(STDERR, "Simulación automática. Falta IOT_API_KEY.\n");
    exit(1);
}

$puerto = (int) ($argv[1] ?? 80);
$receptor = "http://127.0.0.1:{$puerto}/index.php";
$zona = new DateTimeZone('America/Santo_Domingo');

while (true) {
    $ahora = time();
    $intervalo = intdiv($ahora, 120);
    $reloj = (new DateTimeImmutable("@{$ahora}"))->setTimezone($zona);
    $hora = (int) $reloj->format('G') + (int) $reloj->format('i') / 60;
    $cicloDiurno = cos(2 * M_PI * ($hora - 14) / 24);
    $variacion = sin($intervalo / 3) * 0.36;
    $lectura = [
        'temperatura' => round(27.2 + 3.6 * $cicloDiurno + $variacion, 2),
        'humedad' => round(76.0 - 10.0 * $cicloDiurno - 2.5 * $variacion, 2),
        'presion' => round(1014.4 + 0.95 * cos(2 * M_PI * ($hora - 10) / 12) + 0.35 * $variacion, 2),
        'origen' => 'simulado',
    ];
    $contexto = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => [
            'Content-Type: application/json',
            'X-Simulacion-Automatica: 1',
            "X-API-Key: {$clave}",
            'Connection: close',
        ],
        'content' => json_encode($lectura, JSON_THROW_ON_ERROR),
        'follow_location' => 0,
        'timeout' => 6,
    ]]);
    $respuesta = @file_get_contents($receptor, false, $contexto);
    $datos = $respuesta === false ? [] : json_decode($respuesta, true);
    if (isset($datos['id'])) {
        fwrite(STDOUT, "Simulación automática. POST 201. Lectura {$datos['id']}.\n");
    }
    $registrada = isset($datos['id']) || ($datos['estado'] ?? null) === 'Intervalo registrado';
    if (!$registrada) {
        fwrite(STDERR, "Simulación automática. Receptor no disponible. Reintento en 10 s.\n");
    }
    sleep($registrada ? max(1, ($intervalo + 1) * 120 - time()) : 10);
}
