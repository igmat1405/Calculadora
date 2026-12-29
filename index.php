<?php
declare(strict_types=1);

function responder(int $codigo, array $datos): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function conectar(): PDO
{
    $pdo = new PDO(
        getenv('DB_DSN') ?: '',
        getenv('DB_USER') ?: '',
        getenv('DB_PASSWORD') ?: '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function escapar($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

header('Cache-Control: no-store');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($metodo === 'POST') {
    $clave = getenv('IOT_API_KEY');
    if ($clave === false || $clave === '') {
        responder(503, ['error' => 'Receptor sin configurar']);
    }
    if (!hash_equals($clave, $_SERVER['HTTP_X_API_KEY'] ?? '')) {
        responder(401, ['error' => 'Clave inválida']);
    }

    $cuerpo = file_get_contents('php://input', false, null, 0, 4097);
    if ($cuerpo === false || strlen($cuerpo) > 4096) {
        responder(413, ['error' => 'Lectura demasiado grande']);
    }
    $datos = json_decode($cuerpo, true);
    if (!is_array($datos) || json_last_error() !== JSON_ERROR_NONE) {
        responder(400, ['error' => 'JSON inválido']);
    }

    $limites = ['temperatura' => [-40, 85], 'humedad' => [0, 100], 'presion' => [300, 1100]];
    foreach ($limites as $campo => [$minimo, $maximo]) {
        $valor = $datos[$campo] ?? null;
        if ((!is_int($valor) && !is_float($valor)) ||
            !is_finite((float) $valor) || $valor < $minimo || $valor > $maximo) {
            responder(422, ['error' => 'Valor inválido', 'campo' => $campo]);
        }
    }

    $origen = $datos['origen'] ?? null;
    if (!in_array($origen, ['simulado', 'bme280'], true)) {
        responder(422, ['error' => 'Origen inválido']);
    }

    try {
        $pdo = conectar();
        $consulta = $pdo->prepare(
            'INSERT INTO lecturas (temperatura, humedad, presion, origen) VALUES (?, ?, ?, ?)'
        );
        $consulta->execute([
            $datos['temperatura'], $datos['humedad'], $datos['presion'], $origen,
        ]);
        responder(201, ['id' => $pdo->lastInsertId()]);
    } catch (PDOException $error) {
        error_log('Estación IoT. Error de escritura MySQL: ' . $error->getCode());
        responder(503, ['error' => 'Almacenamiento no disponible']);
    }
}

if ($metodo !== 'GET') {
    header('Allow: GET, POST');
    responder(405, ['error' => 'Método no permitido']);
}

try {
    $lecturas = conectar()->query(
        'SELECT id, temperatura, humedad, presion, origen, recibida_en
         FROM lecturas ORDER BY id DESC LIMIT 30'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    error_log('Estación IoT. Error de consulta MySQL: ' . $error->getCode());
    responder(503, ['error' => 'Lecturas no disponibles']);
}

$ultima = $lecturas[0] ?? null;
$indicadores = [
    'temperatura' => ['Temperatura', '°C'],
    'humedad' => ['Humedad relativa', '%'],
    'presion' => ['Presión atmosférica', 'hPa'],
];
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>Estación meteorológica IoT</title>
    <style>
        body { font: 1rem system-ui, sans-serif; color: #173033; background: #f3f8f8;
               max-width: 64rem; margin: auto; padding: 1.5rem; }
        .indicadores { display: grid; gap: 1rem;
                        grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); }
        .indicador { background: white; border: 1px solid #c5dddd;
                     border-radius: .75rem; padding: 1rem; }
        .indicador h2 { font-size: 1rem; margin: 0 0 .5rem; }
        .indicador strong { font-size: 1.5rem; }
        .tabla { overflow-x: auto; margin-top: 1.5rem; }
        table { background: white; border-collapse: collapse; width: 100%; }
        caption, th, td { padding: .7rem; text-align: left; }
        th, td { border-bottom: 1px solid #c5dddd; white-space: nowrap; }
    </style>
</head>
<body>
    <h1>Estación meteorológica IoT</h1>
    <?php if ($ultima): ?>
        <p>Última lectura: <?= escapar($ultima['recibida_en']) ?> UTC
            · Origen: <?= escapar($ultima['origen']) ?></p>
    <?php else: ?>
        <p>Esperando la primera lectura.</p>
    <?php endif; ?>
    <div class="indicadores">
        <?php foreach ($indicadores as $campo => [$etiqueta, $unidad]): ?>
            <article class="indicador">
                <h2><?= escapar($etiqueta) ?></h2>
                <strong><?= escapar($ultima[$campo] ?? '—') ?> <?= escapar($unidad) ?></strong>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if ($lecturas): ?>
        <div class="tabla">
            <table>
                <caption>Últimas <?= count($lecturas) ?> lecturas</caption>
                <thead><tr>
                    <th scope="col">Fecha UTC</th><th scope="col">Temperatura (°C)</th>
                    <th scope="col">Humedad (%)</th><th scope="col">Presión (hPa)</th>
                    <th scope="col">Origen</th>
                </tr></thead>
                <tbody>
                    <?php foreach ($lecturas as $fila): ?>
                        <tr data-lectura-id="<?= escapar($fila['id']) ?>">
                            <td><?= escapar($fila['recibida_en']) ?></td>
                            <td><?= escapar($fila['temperatura']) ?></td>
                            <td><?= escapar($fila['humedad']) ?></td>
                            <td><?= escapar($fila['presion']) ?></td>
                            <td><?= escapar($fila['origen']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</body>
</html>
