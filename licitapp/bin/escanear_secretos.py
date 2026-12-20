#!/usr/bin/env python3
"""
Escaneo de secretos y datos personales antes de publicar el repositorio.

  python3 -I licitapp/bin/escanear_secretos.py [carpeta] [--lista-negra archivo]

Busca: claves de API y tokens, llaves privadas, correos fuera de dominios de ejemplo, teléfonos móviles chilenos
(+569…), RUT, UUID, URLs de túneles temporales (trycloudflare), rutas personales (/Users/…, /home/…) y archivos
que no deberían subirse (.env, volcados SQL, sesiones de WhatsApp, logs). Los valores sintéticos evidentes de los
tests (56911111111, 76.123.456-7, 1111…-1111) se cuentan aparte y no fallan.
Con --lista-negra, además falla si aparece cualquiera de los literales del archivo (uno por línea; no se imprimen).
Sale con código 1 si encuentra algo.
"""
import os
import re
import sys

args = sys.argv[1:]
lista_negra = []
if "--lista-negra" in args:
    i = args.index("--lista-negra")
    with open(args[i + 1], encoding="utf-8") as f:
        lista_negra = [l.strip() for l in f if l.strip() and not l.startswith("#")]
    del args[i:i + 2]
RAIZ = args[0] if args else "."

PATRONES = {
    "clave_api": re.compile(r"\b(sk-ant-[A-Za-z0-9_-]{16,}|sk-[A-Za-z0-9]{24,}|AIza[0-9A-Za-z_-]{30,}|ghp_[A-Za-z0-9]{30,}|"
                            r"gh[ousr]_[A-Za-z0-9]{30,}|xox[abprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16}|lk_[A-Za-z0-9]{20,}|"
                            r"SG\.[A-Za-z0-9_-]{16,}\.[A-Za-z0-9_-]{16,}|eyJ[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{10,})"),
    "llave_privada": re.compile(r"-----BEGIN [A-Z ]*PRIVATE KEY-----"),
    "asignacion_secreta": re.compile(r"\b[A-Z0-9_]*(API_KEY|TOKEN|SECRET|PASS|PASSWORD|TICKET|ENCRYPTION_KEY)\s*=\s*['\"]?([A-Za-z0-9+/=_.-]{12,})"),
    "correo": re.compile(r"\b[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}\b"),
    "telefono_cl": re.compile(r"(?<![\d.])(?:\+?56[\s-]?9[\s-]?\d{4}[\s-]?\d{4}|9[\s-]\d{4}[\s-]\d{4})(?![\d])"),
    "rut": re.compile(r"(?<![\d.])\d{1,2}\.?\d{3}\.?\d{3}-[\dkK](?![\w])"),
    "uuid": re.compile(r"\b[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\b"),
    "tunel_temporal": re.compile(r"trycloudflare|ngrok-free\.app|ngrok\.io|loca\.lt", re.I),
    "ruta_personal": re.compile(r"/Users/[A-Za-z0-9._-]+|/home/[A-Za-z][A-Za-z0-9_-]+/|C:\\{1,2}Users\\{1,2}[A-Za-z0-9._-]+", re.I),
}
CORREO_PERMITIDO = re.compile(r"(\.test|\.example|\.invalid|\.localhost|@example\.(com|org|net)|@licitador\.app|"
                              r"@anthropic\.com|@[a-z0-9.-]*\.local|@c\.us|@s\.whatsapp\.net|@upload\.wikimedia\.org)$", re.I)
ARCHIVOS_PROHIBIDOS = re.compile(r"(^|/)(\.env(\.(?!example$)[^/]*)?|.*\.log|.*\.sql\.gz|.*\.dump|auth_info[^/]*|creds\.json|"
                                 r"node_modules|vendor)$")


def sintetico(digitos: str) -> bool:
    """Número de prueba evidente: pocos dígitos distintos, ceros en fila o escalera."""
    return (len(set(digitos)) <= 3 or "0000" in digitos or "000" in digitos[:4] or "123456" in digitos or "234567" in digitos
            or "654321" in digitos or "XXXX" in digitos)


def uuid_sintetico(u: str) -> bool:
    return len(set(u.replace("-", "").lower())) <= 2


def falso_positivo(tipo: str, valor: str, linea: str) -> bool:
    if tipo == "correo":
        return bool(CORREO_PERMITIDO.search(valor)) or valor.endswith(("@2x.png", "@3x.png")) or re.search(r"@\d+\.\d+", valor) is not None
    if tipo == "telefono_cl":
        d = re.sub(r"\D", "", valor)[-8:]
        return sintetico(d)
    if tipo == "rut":
        return sintetico(re.sub(r"\D", "", valor.split("-")[0]))
    if tipo == "uuid":
        return uuid_sintetico(valor)
    if tipo == "ruta_personal":
        return re.search(r"(USUARIO|usuario|tu-usuario|user|<[^>]*>|[\\/]x)/?$", valor) is not None
    if tipo == "asignacion_secreta":
        v = valor.split("=", 1)[-1].strip(" '\"=")
        return bool(re.search(r"(prueba|test|demo|ejemplo|example|xxxx|cambiar|placeholder|secreto|dummy|fake|token-|tok-|firma-|e2e|process\.env|node)", v, re.I)
                    or re.fullmatch(r"[A-Z0-9_]+", v) is not None)
    return False


hallazgos, sinteticos, archivos_malos = [], {}, []
for raiz, dirs, archivos in os.walk(RAIZ):
    if ".git" in dirs:
        dirs.remove(".git")
    for d in list(dirs):
        rel = os.path.relpath(os.path.join(raiz, d), RAIZ)
        if ARCHIVOS_PROHIBIDOS.search(rel):
            archivos_malos.append(rel + "/")
            dirs.remove(d)
    for nombre in archivos:
        ruta = os.path.join(raiz, nombre)
        rel = os.path.relpath(ruta, RAIZ)
        if ARCHIVOS_PROHIBIDOS.search(rel):
            archivos_malos.append(rel)
        if rel.endswith("escanear_secretos.py"):
            continue
        try:
            with open(ruta, encoding="utf-8") as f:
                lineas = f.read().splitlines()
        except (UnicodeDecodeError, OSError):
            # binario: solo la lista negra, en bytes
            if lista_negra:
                datos = open(ruta, "rb").read()
                for lit in lista_negra:
                    if lit.encode() in datos:
                        hallazgos.append((rel, 0, "lista_negra", "(literal oculto)"))
            continue
        for n, linea in enumerate(lineas, 1):
            for tipo, patron in PATRONES.items():
                for m in patron.finditer(linea):
                    valor = m.group(0)
                    if falso_positivo(tipo, valor, linea):
                        sinteticos[tipo] = sinteticos.get(tipo, 0) + 1
                    else:
                        hallazgos.append((rel, n, tipo, valor[:80]))
            for lit in lista_negra:
                if lit in linea:
                    hallazgos.append((rel, n, "lista_negra", "(literal oculto)"))

print(f"Escaneo de {os.path.abspath(RAIZ)}")
if archivos_malos:
    print("\nArchivos o carpetas que no deberían publicarse:")
    for a in archivos_malos:
        print("  ✗", a)
if hallazgos:
    print("\nHallazgos:")
    for rel, n, tipo, valor in hallazgos:
        print(f"  ✗ [{tipo}] {rel}:{n}  {valor}")
print("\nValores sintéticos de prueba ignorados: " + (", ".join(f"{k}={v}" for k, v in sorted(sinteticos.items())) or "ninguno"))
total = len(hallazgos) + len(archivos_malos)
print(f"Resultado: {'LIMPIO' if total == 0 else f'{total} problema(s)'}" + (f" (lista negra: {len(lista_negra)} literales revisados)" if lista_negra else ""))
sys.exit(1 if total else 0)
