<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=120');

// Una consulta por intervalo y por contenedor, independientemente de cuántos visitantes haya.
$cache = fopen(sys_get_temp_dir() . '/estacion-santo-domingo-ambiente.json', 'c+');
if ($cache === false || !flock($cache, LOCK_EX)) {
    http_response_code(503);
    echo 'null';
    exit;
}

$ahora = time();
$entrada = json_decode(stream_get_contents($cache), true);
if (($entrada['vence'] ?? 0) <= $ahora) {
    $url = 'https://api.open-meteo.com/v1/forecast?latitude=18.46&longitude=-69.91'
        . '&current=weather_code,is_day&timezone=America%2FSanto_Domingo&timeformat=unixtime';
    $servidor = stream_context_create(['http' => ['timeout' => 4, 'follow_location' => 0]]);
    $contenido = @file_get_contents($url, false, $servidor, 0, 12000);
    $clima = $contenido === false ? null : (json_decode($contenido, true)['current'] ?? null);
    $datos = null;
    if (is_int($clima['weather_code'] ?? null)
        && in_array($clima['is_day'] ?? null, [0, 1], true)
        && is_int($clima['time'] ?? null) && abs($ahora - $clima['time']) <= 2700) {
        $datos = ['codigo' => $clima['weather_code'], 'dia' => $clima['is_day']];
    }
    $entrada = ['vence' => $ahora + ($datos === null ? 120 : 900), 'datos' => $datos];
    rewind($cache);
    ftruncate($cache, 0);
    fwrite($cache, json_encode($entrada, JSON_THROW_ON_ERROR));
}
fclose($cache);

if ($entrada['datos'] === null) {
    http_response_code(503);
}
echo json_encode($entrada['datos'], JSON_THROW_ON_ERROR);
