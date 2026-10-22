"""Extrae el texto de un PDF (incluidos los cifrados con clave de usuario vacía, como los resúmenes bancarios).

Uso:  python extract_text.py <archivo.pdf>
Salida: el texto por stdout (UTF-8), con una línea "<<<PAGE n>>>" antes de cada página.
Códigos de salida: 0 ok · 2 uso incorrecto o archivo ilegible · 3 pide contraseña · 4 PDF sin texto.

Es un puente fino: no interpreta nada del contenido. La lectura de cada resumen vive en PHP
(App\\Services\\Statements), así que cambiar esto por pdftotext (poppler) es cambiar un solo adaptador.
"""
import sys

from pypdf import PdfReader
from pypdf.errors import PdfReadError


def main() -> int:
    if len(sys.argv) != 2:
        print("uso: extract_text.py <archivo.pdf>", file=sys.stderr)
        return 2

    sys.stdout.reconfigure(encoding="utf-8")
    try:
        reader = PdfReader(sys.argv[1])
        if reader.is_encrypted and not reader.decrypt(""):
            print("el PDF pide contraseña", file=sys.stderr)
            return 3

        parts = []
        for number, page in enumerate(reader.pages, start=1):
            parts.append(f"<<<PAGE {number}>>>")
            parts.append(page.extract_text() or "")
    except (OSError, PdfReadError) as exc:
        print(f"no se pudo leer el PDF: {exc}", file=sys.stderr)
        return 2

    text = "\n".join(parts)
    if not text.replace("<<<PAGE", "").strip():
        print("el PDF no tiene texto extraíble (¿es una imagen escaneada?)", file=sys.stderr)
        return 4

    print(text)
    return 0


if __name__ == "__main__":
    sys.exit(main())
