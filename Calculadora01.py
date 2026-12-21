def calcular(primero, operador, segundo):
    if operador == "+":
        return primero + segundo
    if operador == "-":
        return primero - segundo
    if operador == "*":
        return primero * segundo
    if operador == "/":
        return primero / segundo
    raise ValueError("Operación no válida.")


def leer_numero(mensaje):
    while True:
        try:
            return float(input(mensaje).strip().replace(",", "."))
        except ValueError:
            print("Escribe un número válido.")


def main():
    print("Calculadora básica")

    while True:
        operador = input("Operación (+, -, *, /) o S para salir: ").strip().lower()

        if operador == "s":
            break

        if operador not in ("+", "-", "*", "/"):
            print("Elige una operación válida.")
            continue

        primero = leer_numero("Primer número: ")
        segundo = leer_numero("Segundo número: ")

        try:
            resultado = calcular(primero, operador, segundo)
            print(f"Resultado: {resultado:g}")
        except ZeroDivisionError:
            print("No se puede dividir entre cero.")


if __name__ == "__main__":
    main()