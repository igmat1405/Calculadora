#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <time.h>

#define SIMULACION 1
#define SOLO_MONITOR_SERIE 1

#if !SIMULACION
#include <Wire.h>
#include <Adafruit_BME280.h>
Adafruit_BME280 sensor;
bool sensorListo = false;
#endif

const char* WIFI_SSID = "Wokwi-GUEST";
const char* WIFI_PASSWORD = "";
const char* URL = "https://tu-host/index.php";
const char* API_KEY = "TU_CLAVE";
const char* CERTIFICADO_CA = R"PEM(
PEGA_AQUI_EL_CERTIFICADO_RAIZ_PEM_DE_TU_HOST
)PEM";

void setup() {
    Serial.begin(115200);

#if !SIMULACION
    Wire.begin(21, 22);
    sensorListo = sensor.begin(0x76) || sensor.begin(0x77);
    if (!sensorListo) Serial.println("BME280 no detectado.");
#endif

#if !SOLO_MONITOR_SERIE
    WiFi.mode(WIFI_STA);
    WiFi.setAutoReconnect(true);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    configTime(0, 0, "pool.ntp.org");
#endif
}

void loop() {
#if !SOLO_MONITOR_SERIE
    if (WiFi.status() != WL_CONNECTED || time(nullptr) < 1700000000) {
        Serial.println("Esperando Wi-Fi y sincronización horaria.");
        delay(2000);
        return;
    }
#endif

#if SIMULACION
    int paso = (millis() / 30000UL) % 8;
    float temperatura = 25.0f + paso * 0.25f;
    float humedad = 60.0f + paso;
    float presion = 1012.0f + paso * 0.2f;
    const char* origen = "simulado";
#else
    if (!sensorListo) {
        delay(5000);
        return;
    }
    float temperatura = sensor.readTemperature();
    float humedad = sensor.readHumidity();
    float presion = sensor.readPressure() / 100.0f;
    const char* origen = "bme280";
#endif

    if (!isfinite(temperatura) || !isfinite(humedad) || !isfinite(presion)) {
        Serial.println("Lectura inválida.");
        delay(30000);
        return;
    }

    char json[160];
    snprintf(json, sizeof(json),
             "{\"temperatura\":%.2f,\"humedad\":%.2f,\"presion\":%.2f,\"origen\":\"%s\"}",
             temperatura, humedad, presion, origen);

#if SOLO_MONITOR_SERIE
    Serial.println(json);
#else
    WiFiClientSecure cliente;
    cliente.setCACert(CERTIFICADO_CA);

    HTTPClient http;
    if (http.begin(cliente, URL)) {
        http.setTimeout(10000);
        http.addHeader("Content-Type", "application/json");
        http.addHeader("X-API-Key", API_KEY);
        int codigo = http.POST(String(json));
        Serial.printf("Resultado POST: %d\n", codigo);
        if (codigo == HTTP_CODE_CREATED) {
            Serial.println(http.getString());
        }
        http.end();
    } else {
        Serial.println("No se pudo iniciar la conexión HTTPS.");
    }
#endif
    delay(30000);
}
