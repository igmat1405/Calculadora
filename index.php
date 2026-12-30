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

function medicion($valor): string
{
    return number_format((float) $valor, 2, ',', '');
}

function origenVisible(string $origen): string
{
    return $origen === 'simulado' ? 'Simulación' : 'Sensor BME280';
}

function horaDominicana(string $fecha): string
{
    return (new DateTimeImmutable($fecha, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('America/Santo_Domingo'))
        ->format('d/m/Y H:i:s');
}

header('Cache-Control: no-store');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$simulacionActiva = getenv('IOT_SIMULACION_AUTOMATICA') === '1';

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
        // Durante un redespliegue, dos procesos pueden intentar publicar el mismo intervalo.
        $automatica = $simulacionActiva && $origen === 'simulado'
            && ($_SERVER['HTTP_X_SIMULACION_AUTOMATICA'] ?? '') === '1';
        if ($automatica) {
            if ((int) $pdo->query("SELECT GET_LOCK('estacion_simulacion', 2)")->fetchColumn() !== 1) {
                responder(503, ['error' => 'Simulación ocupada']);
            }
            $ultimaSimulada = $pdo->query(
                "SELECT UNIX_TIMESTAMP(recibida_en) FROM lecturas WHERE origen = 'simulado' ORDER BY id DESC LIMIT 1"
            )->fetchColumn();
            if ((int) $ultimaSimulada >= intdiv(time(), 120) * 120) {
                $pdo->query("SELECT RELEASE_LOCK('estacion_simulacion')");
                responder(200, ['estado' => 'Intervalo registrado']);
            }
        }
        $consulta = $pdo->prepare(
            'INSERT INTO lecturas (temperatura, humedad, presion, origen) VALUES (?, ?, ?, ?)'
        );
        $consulta->execute([
            $datos['temperatura'], $datos['humedad'], $datos['presion'], $origen,
        ]);
        $id = $pdo->lastInsertId();
        if ($automatica) {
            $pdo->query("SELECT RELEASE_LOCK('estacion_simulacion')");
        }
        responder(201, ['id' => $id]);
    } catch (PDOException $error) {
        error_log('Estación IoT. Error de escritura MySQL: ' . $error->getCode());
        responder(503, ['error' => 'Almacenamiento no disponible']);
    }
}

if ($metodo !== 'GET') {
    header('Allow: GET, POST');
    responder(405, ['error' => 'Método no permitido']);
}

$conexionDisponible = true;
try {
    $lecturas = conectar()->query(
        'SELECT id, temperatura, humedad, presion, origen, recibida_en
         FROM lecturas ORDER BY id DESC LIMIT 30'
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $error) {
    error_log('Estación IoT. Error de consulta MySQL: ' . $error->getCode());
    if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') === false) {
        responder(503, ['error' => 'Lecturas no disponibles']);
    }
    http_response_code(503);
    $lecturas = [];
    $conexionDisponible = false;
}

$ultima = $lecturas[0] ?? null;
$recientes = $ultima === null ? [] : array_reverse(array_slice(array_filter(
    $lecturas,
    static fn(array $fila): bool => $fila['origen'] === $ultima['origen']
), 0, 12));
$indicadores = [
    'temperatura' => ['Temperatura', '°C'],
    'humedad' => ['Humedad relativa', '%'],
    'presion' => ['Presión atmosférica', 'hPa'],
];
?>
<!doctype html>
<html lang="es-DO">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <noscript><meta http-equiv="refresh" content="30"></noscript>
    <meta name="description" content="Panel de temperatura, humedad y presión de una estación meteorológica IoT, con horario de República Dominicana.">
    <meta name="theme-color" content="#102d41">
    <title>Estación meteorológica IoT | República Dominicana</title>
    <link rel="stylesheet" href="./estacion.css?v=3">
</head>
<body>
    <div class="atmosfera" aria-hidden="true"></div>
    <header class="barra">
        <div class="marco barra-interior">
            <a class="marca" href="./index.php"><span class="marca-icono" aria-hidden="true"></span>Estación IoT</a>
            <nav aria-label="Secciones del panel">
                <a href="#lecturas">Lecturas</a>
                <a href="#historial">Historial</a>
            </nav>
            <a class="actualizar" href="./index.php">Actualizar</a>
        </div>
    </header>
    <main class="marco">
        <section class="cabecera" aria-labelledby="titulo-panel">
            <img class="costa" src="./costa-dominicana.webp" alt="" fetchpriority="high">
            <div class="nubes" aria-hidden="true"></div>
            <div class="lluvia" aria-hidden="true"></div>
            <div class="cabecera-contenido">
                <p class="region">República Dominicana</p>
                <h1 id="titulo-panel">Estación<br>meteorológica IoT</h1>
                <div class="cabecera-estado">
                    <?php if ($ultima): ?>
                        <span class="origen <?= $ultima['origen'] === 'simulado' ? 'simulado' : 'sensor' ?>"><?= origenVisible($ultima['origen']) ?></span>
                        <span>Última lectura <time datetime="<?= escapar(str_replace(' ', 'T', $ultima['recibida_en'])) ?>Z"><?= horaDominicana($ultima['recibida_en']) ?> AST</time></span>
                    <?php elseif (!$conexionDisponible): ?>
                        <span class="origen sin-datos">Conexión no disponible</span>
                    <?php else: ?>
                        <span class="origen sin-datos">Esperando la primera lectura</span>
                    <?php endif; ?>
                </div>
                <p class="ambiente">
                    <span id="ambiente-local">Santo Domingo · Hora local</span>
                    <a id="fuente-ambiente" href="https://open-meteo.com/" hidden>Open-Meteo</a>
                </p>
            </div>
            <span class="credito-escena">Costa de Santo Domingo · Imagen ilustrativa</span>
        </section>

        <section id="lecturas" aria-labelledby="titulo-lecturas">
            <div class="encabezado-seccion">
                <h2 id="titulo-lecturas">Últimas lecturas</h2>
                <span><?= $simulacionActiva ? 'Lectura simulada cada 2 min · Panel cada 30 s' : 'Actualización del panel cada 30 s' ?></span>
            </div>
            <div class="indicadores">
                <?php foreach ($indicadores as $campo => [$etiqueta, $unidad]): ?>
                    <article class="indicador <?= $campo ?>">
                        <h3><span class="icono" aria-hidden="true"></span><?= $etiqueta ?></h3>
                        <div class="medicion"><strong><?= $ultima ? medicion($ultima[$campo]) : '—' ?></strong><span><?= $unidad ?></span></div>
                        <?php if (count($recientes) > 1): ?>
                            <?php
                            $serie = array_map('floatval', array_column($recientes, $campo));
                            $minimo = min($serie);
                            $maximo = max($serie);
                            $rango = $maximo - $minimo;
                            ?>
                            <div class="tendencia" role="img" aria-label="Tendencia de <?= escapar($etiqueta) ?>. Mínimo <?= medicion($minimo) ?>, máximo <?= medicion($maximo) ?> <?= $unidad ?>.">
                                <?php foreach ($serie as $valor): ?>
                                    <span style="--altura:<?= $rango > 0 ? (int) round(25 + 75 * ($valor - $minimo) / $rango) : 50 ?>%"></span>
                                <?php endforeach; ?>
                            </div>
                            <p class="referencia">Últimas <?= count($serie) ?> lecturas del mismo origen</p>
                        <?php elseif ($ultima): ?>
                            <p class="referencia">La tendencia aparece con dos lecturas.</p>
                        <?php else: ?>
                            <p class="referencia">Sin medición disponible</p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section id="historial" aria-labelledby="titulo-historial">
            <div class="encabezado-seccion">
                <h2 id="titulo-historial">Historial de lecturas</h2>
                <?php if ($lecturas): ?><span>Últimos <?= count($lecturas) ?> registros</span><?php endif; ?>
            </div>
            <?php if ($lecturas): ?>
                <div class="tabla" role="region" aria-label="Tabla de mediciones" tabindex="0">
                    <table aria-labelledby="titulo-historial">
                        <thead><tr>
                            <th scope="col">Fecha y hora (AST)</th><th scope="col">Temperatura (°C)</th>
                            <th scope="col">Humedad (%)</th><th scope="col">Presión (hPa)</th>
                            <th scope="col">Origen</th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($lecturas as $fila): ?>
                                <tr data-lectura-id="<?= escapar($fila['id']) ?>">
                                    <td><time datetime="<?= escapar(str_replace(' ', 'T', $fila['recibida_en'])) ?>Z"><?= horaDominicana($fila['recibida_en']) ?></time></td>
                                    <td><?= medicion($fila['temperatura']) ?></td>
                                    <td><?= medicion($fila['humedad']) ?></td>
                                    <td><?= medicion($fila['presion']) ?></td>
                                    <td><span class="origen <?= $fila['origen'] === 'simulado' ? 'simulado' : 'sensor' ?>"><?= origenVisible($fila['origen']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="vacio"><?= $conexionDisponible
                    ? 'El historial aparecerá cuando la estación reciba su primera lectura.'
                    : 'La estación no puede consultar las lecturas en este momento. Vuelve a intentar en unos instantes.' ?></p>
            <?php endif; ?>
        </section>
    </main>
    <script>
        const estadosCielo = [
            [[0], 'despejado', 'Cielo despejado'],
            [[1, 2], 'parcial', 'Parcialmente nublado'],
            [[3], 'cubierto', 'Cielo cubierto'],
            [[45, 48], 'cubierto', 'Niebla'],
            [[51, 53, 55, 56, 57], 'lluvia', 'Llovizna'],
            [[61, 63, 65, 66, 67], 'lluvia', 'Lluvia'],
            [[71, 73, 75, 77, 85, 86], 'cubierto', 'Nieve'],
            [[80, 81, 82], 'lluvia', 'Chubascos'],
            [[95, 96, 99], 'lluvia', 'Tormenta'],
        ];
        const relojDominicano = new Intl.DateTimeFormat('es-DO', {
            timeZone: 'America/Santo_Domingo', hour: 'numeric', hourCycle: 'h23'
        });
        const momentos = { amanecer: 'Amanecer', dia: 'Día', tarde: 'Atardecer', noche: 'Noche' };
        const textoAmbiente = document.getElementById('ambiente-local');
        const fuenteAmbiente = document.getElementById('fuente-ambiente');
        let estadoLocal = null;

        function mostrarAmbiente() {
            const hora = Number(relojDominicano.format());
            let momento = hora < 6 || hora >= 19 ? 'noche' : hora < 8 ? 'amanecer' : hora < 17 ? 'dia' : 'tarde';
            const estado = estadoLocal && estadosCielo.find(([codigos]) => codigos.includes(estadoLocal.codigo));
            if (estadoLocal?.dia === 1 && momento === 'noche') momento = 'dia';
            if (estadoLocal?.dia === 0 && momento === 'dia') momento = 'noche';
            document.body.dataset.momento = momento;
            document.body.dataset.cielo = estado ? estado[1] : 'local';
            textoAmbiente.textContent = 'Santo Domingo · ' + (estado ? estado[2] : momentos[momento]);
            fuenteAmbiente.hidden = !estado;
        }

        async function consultarAmbiente() {
            try {
                const respuesta = await fetch('./ambiente.php');
                estadoLocal = respuesta.ok ? await respuesta.json() : null;
            } catch {
                estadoLocal = null;
            }
            mostrarAmbiente();
            setTimeout(consultarAmbiente, estadoLocal ? 900000 : 120000);
        }
        mostrarAmbiente();
        consultarAmbiente();
        setInterval(mostrarAmbiente, 60000);

        async function actualizarLecturas() {
            try {
                const respuesta = await fetch(location.pathname, { cache: 'no-store' });
                if (!respuesta.ok) return;
                const panel = new DOMParser().parseFromString(await respuesta.text(), 'text/html');
                const ultimaVisible = document.querySelector('#historial [data-lectura-id]')?.dataset.lecturaId;
                const nuevaUltima = panel.querySelector('#historial [data-lectura-id]')?.dataset.lecturaId;
                if (ultimaVisible === nuevaUltima) return;

                for (const selector of ['.cabecera-estado', '#lecturas', '#historial']) {
                    const actual = document.querySelector(selector);
                    const nuevo = panel.querySelector(selector);
                    if (!nuevo || actual.contains(document.activeElement)) continue;
                    actual.replaceChildren(...nuevo.childNodes);
                }
            } catch {
                // Conserva la última lectura visible hasta la siguiente consulta.
            } finally {
                setTimeout(actualizarLecturas, 30000);
            }
        }
        setTimeout(actualizarLecturas, 30000);
    </script>
</body>
</html>
