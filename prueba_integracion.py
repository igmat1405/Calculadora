"""Verifica el contrato HTTP contra una instancia de pruebas de la estación."""

import argparse
from datetime import datetime, timedelta, timezone
import json
import os
import re
from urllib.error import HTTPError
from urllib.request import Request, urlopen


def consultar(url, cuerpo=None, clave=None, metodo=None):
    solicitud = Request(url, data=cuerpo, method=metodo)
    if cuerpo is not None:
        solicitud.add_header("Content-Type", "application/json")
    if clave is not None:
        solicitud.add_header("X-API-Key", clave)
    try:
        respuesta = urlopen(solicitud, timeout=15)
    except HTTPError as error:
        respuesta = error
    with respuesta:
        return respuesta.status, respuesta.read().decode("utf-8")


def esperar(estado, esperado, caso):
    if estado != esperado:
        raise RuntimeError(f"{caso}: HTTP {estado}, se esperaba HTTP {esperado}")
    print(f"{caso}: HTTP {estado}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("url", nargs="?", default="http://127.0.0.1:8080/index.php")
    parser.add_argument("--lectura", help="Lectura JSON del monitor serie para reenviar al servidor")
    args = parser.parse_args()
    clave = os.environ.get("IOT_API_KEY")
    if not clave:
        parser.error("Define IOT_API_KEY con la clave del entorno de pruebas")

    lectura = dict(temperatura=25.37, humedad=63, presion=1012.45, origen="simulado")
    if args.lectura:
        lectura = json.loads(args.lectura)
    cuerpo = json.dumps(lectura).encode()
    esperar(consultar(args.url, cuerpo, clave + "-invalida")[0], 401, "Clave inválida")
    esperar(consultar(args.url, b"{", clave)[0], 400, "JSON inválido")
    fuera_de_rango = json.dumps(dict(lectura, humedad=101)).encode()
    esperar(consultar(args.url, fuera_de_rango, clave)[0], 422, "Humedad fuera de rango")
    esperar(consultar(args.url, metodo="PUT")[0], 405, "Método rechazado")

    estado, respuesta = consultar(args.url, cuerpo, clave)
    esperar(estado, 201, "Lectura válida")
    lectura_id = str(json.loads(respuesta)["id"])
    if not lectura_id.isdigit() or int(lectura_id) < 1:
        raise RuntimeError("El POST devolvió un ID inválido")

    estado, pagina = consultar(args.url)
    esperar(estado, 200, "Dashboard")
    fila = re.search(rf'<tr data-lectura-id="{lectura_id}">(.*?)</tr>', pagina, re.S)
    valores = [f"{lectura[campo]:.2f}".replace(".", ",") for campo in ("temperatura", "humedad", "presion")]
    origen = "Simulación" if lectura["origen"] == "simulado" else "Sensor BME280"
    if not fila or any(f"<td>{valor}</td>" not in fila[1] for valor in valores) or f">{origen}</span>" not in fila[1]:
        raise RuntimeError("El dashboard no muestra la fila creada con los valores esperados")
    hora = re.search(r'<time datetime="([^"]+)">([^<]+)</time>', fila[1])
    if not hora:
        raise RuntimeError("El dashboard no indica la hora de la lectura")
    local = datetime.fromisoformat(hora[1]).astimezone(timezone(timedelta(hours=-4)))
    if hora[2] != local.strftime("%d/%m/%Y %H:%M:%S"):
        raise RuntimeError("La hora del historial no corresponde a República Dominicana")
    print(f"Lectura verificada en el dashboard: ID {lectura_id}")


if __name__ == "__main__":
    main()
