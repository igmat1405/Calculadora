# Estación meteorológica IoT · República Dominicana

Una placa ESP32 envía temperatura, humedad relativa y presión a `index.php` por HTTP POST. PHP guarda las lecturas en MySQL y usa el mismo archivo para mostrar indicadores y el historial.

El panel utiliza el horario dominicano (AST) y distingue las muestras simuladas de las mediciones del BME280. La escena ilustrativa de Santo Domingo y el fondo del panel cambian con la hora local. El contexto de [Open-Meteo](https://open-meteo.com/) ajusta las nubes y la lluvia de forma visual. Si la fuente no está disponible, se usa la hora dominicana. La preferencia de movimiento reducido desactiva las animaciones.

- [Panel público de la estación](https://estacion-clima-rd.up.railway.app/)
- [Editar la rama `pruebas-iot` en VS Code](https://vscode.dev/github/igmat1405/Calculadora/tree/pruebas-iot)

Railway despliega PHP y MySQL desde `pruebas-iot`. Para actualizar el panel, modifica `index.php` o `estacion.css`, prueba el cambio y súbelo a esa rama.

## Lecturas simuladas automáticas

En Railway, `simulador.php` genera temperatura, humedad y presión con una variación gradual a lo largo del día. Envía un POST autenticado al receptor del mismo contenedor cada dos minutos. Las mediciones se guardan en MySQL como simuladas y aparecen en el panel aunque el navegador haya estado cerrado. El panel consulta los cambios cada 30 segundos.

Para detener el generador, configura `IOT_SIMULACION_AUTOMATICA=0` en el servicio PHP. Docker Compose lo deja desactivado en local y permite habilitarlo con `IOT_SIMULACION_AUTOMATICA=1` en `.env`. El envío del ESP32 por HTTPS utiliza el mismo receptor.

La simulación depende de que PHP y MySQL estén disponibles en Railway. Las escrituras periódicas consumen recursos de la cuota de alojamiento.

## Verificación del despliegue

La prueba de integración envió tres POST por HTTPS desde un cliente de pruebas. Railway respondió `201 Created` y el historial mostró los mismos IDs y valores guardados en MySQL.

| ID | Temperatura | Humedad relativa | Presión | Origen |
| --- | --- | --- | --- | --- |
| 1 | 26,25 °C | 68,50 % | 1013,40 hPa | Simulación |
| 2 | 26,80 °C | 67,25 % | 1013,57 hPa | Simulación |
| 3 | 27,35 °C | 66,00 % | 1013,74 hPa | Simulación |

Wokwi generó el JSON en el monitor serie. El envío directo desde el simulador sigue pendiente. En la prueba de red, el ESP32 virtual resolvió el dominio y abrió el puerto 443, pero la conexión HTTPS terminó antes de recibir una respuesta HTTP.

## Caracterización técnica

| Componente | Función en la estación |
| --- | --- |
| ESP32-DevKitC V4 | Ejecuta el firmware y envía las lecturas por Wi-Fi. En el montaje físico, `sketch.ino` usa GPIO 21 (SDA) y GPIO 22 (SCL) para I²C. [Espressif](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32/esp32-devkitc/user_guide.html) |
| BME280 | Sensor digital Bosch de temperatura, humedad relativa y presión. Admite I²C y SPI. El rango de presión es de 300 a 1100 hPa. El firmware convierte los pascales a hectopascales. [Bosch Sensortec](https://www.bosch-sensortec.com/en/products/environmental-sensors/humidity-sensors-bme280) |
| Wokwi | El diagrama ejecuta un ESP32 virtual. Con `SIMULACION 1`, el firmware genera mediciones por software y las identifica como `simulado`. El monitor serie muestra el resultado de cada solicitud. [Wokwi](https://docs.wokwi.com/guides/esp32) |
| MySQL | Almacena las lecturas en la tabla `lecturas`, que usa InnoDB, números decimales y marcas de tiempo. [MySQL](https://dev.mysql.com/doc/refman/8.4/en/innodb-introduction.html) |
| PHP | Recibe y valida el JSON, consulta MySQL mediante PDO y renderiza los indicadores y la tabla de las últimas 30 lecturas. [PDO MySQL](https://www.php.net/manual/en/ref.pdo-mysql.php) |
| HTTP POST | El firmware envía JSON con `Content-Type: application/json` y se autentica con `X-API-Key`. La respuesta `201 Created` incluye el ID de la lectura insertada. El firmware usa HTTPS. [RFC 9110](https://www.rfc-editor.org/rfc/rfc9110.html#section-9.3.3) |

## Prueba local de PHP y MySQL

1. En la carpeta de este README, copia `.env.example` como `.env` y define los tres valores. Usa credenciales de prueba distintas y mantenlas fuera de Git.
2. Ejecuta `docker compose up --build -d`. El esquema se importa al inicializar el volumen de MySQL. Consulta `docker compose ps` para verificar el estado.
3. Abre http://127.0.0.1:8080/index.php. Al iniciar con un volumen nuevo, la base está vacía.
4. En PowerShell, carga la clave local y envía una lectura de prueba.

```powershell
$apiKey = ((Get-Content -LiteralPath .env | Where-Object { $_ -match '^IOT_API_KEY=' }) -split '=', 2)[1]
$lectura = @{ temperatura = 25.37; humedad = 63; presion = 1012.45; origen = 'simulado' } | ConvertTo-Json -Compress
$respuesta = Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:8080/index.php' `
    -Method Post -Headers @{ 'X-API-Key' = $apiKey } -ContentType 'application/json' -Body $lectura
$respuesta | Select-Object StatusCode, Content
```

Verifica que la respuesta sea `201`, que el ID de la respuesta exista en `lecturas` y que aparezca la medición en el dashboard. Repite la prueba con una clave incorrecta (`401`) y con una humedad mayor a 100 (`422`).

También puedes automatizar las comprobaciones HTTP con Python 3. Define `IOT_API_KEY` con la misma clave del servidor de pruebas y ejecuta `python prueba_integracion.py`. El script realiza las pruebas de error y compara el ID de la respuesta con la fila del dashboard.

## Simulación y publicación

1. Configura un ESP32 en Wokwi con `diagram.json` y `sketch.ino`. Con `SIMULACION 1` y `SOLO_MONITOR_SERIE 1` verás una lectura JSON en el monitor serie cada 30 segundos.
2. Para probar el envío, cambia `SOLO_MONITOR_SERIE` a `0` en una copia de prueba. Mantén `Wokwi-GUEST` y ajusta `URL`, `API_KEY` y `CERTIFICADO_CA` para el endpoint HTTPS de pruebas. Usa únicamente datos simulados y una clave temporal en el gateway público. Para alcanzar un servidor local desde Wokwi se requiere el gateway privado. [Redes de Wokwi](https://docs.wokwi.com/guides/esp32-wifi)
3. Busca la respuesta `201` y el ID en el monitor serie. Comprueba que el historial del panel muestre la misma lectura.
4. Para reproducir el despliegue, conecta el servicio PHP a la rama `pruebas-iot` y agrega MySQL a la red privada del mismo proyecto. Configura `DB_DSN`, `DB_USER`, `DB_PASSWORD` e `IOT_API_KEY` como variables del servicio PHP. Usa el puerto 80 del contenedor para el dominio HTTPS. [Variables de Railway](https://docs.railway.com/variables) · [MySQL en Railway](https://docs.railway.com/databases/mysql)

### MySQL con inicialización automática en Railway

En un proyecto de pruebas nuevo, crea un servicio `db` desde la misma rama que el servicio PHP. En `db`, configura `RAILWAY_DOCKERFILE_PATH=Dockerfile.mysql`, `MYSQL_DATABASE=estacion`, `MYSQL_USER=estacion`, `MYSQL_PASSWORD` y `MYSQL_ROOT_PASSWORD`. Asocia un volumen a `/var/lib/mysql` antes del primer arranque. La imagen importará `esquema.sql` al inicializar un volumen vacío. [Dockerfiles](https://docs.railway.com/builds/dockerfiles) · [Volúmenes](https://docs.railway.com/volumes)

En el servicio PHP, usa `mysql:host=db.railway.internal;port=3306;dbname=estacion;charset=utf8mb4` como `DB_DSN`. Usa `estacion` como `DB_USER` y la referencia `${{db.MYSQL_PASSWORD}}` como `DB_PASSWORD`. Define una clave temporal para `IOT_API_KEY`. Genera un dominio HTTPS solo para PHP.

Cuando termine el periodo de prueba, selecciona Free en Plans y vuelve a desplegar. El plan Free incluye US$5 de recursos al mes sin tarjeta. Los servicios se suspenden por inactividad y pueden detenerse hasta el siguiente ciclo si se agota la cuota. [Plan Free de Railway](https://docs.railway.com/pricing/free-plan)

## Material de entrega

En la carpeta `entrega/` del proyecto local están el borrador del informe, el video, el JSON del monitor serie y el registro de la prueba. La prueba reenvió la lectura capturada en Wokwi con un cliente HTTP y verificó la misma fila en MySQL y el dashboard local.
