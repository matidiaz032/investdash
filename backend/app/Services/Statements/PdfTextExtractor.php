<?php

namespace App\Services\Statements;

/**
 * Puerto: "dame el texto de este PDF". Los parsers no saben cómo se obtiene.
 *
 * Hoy hay un adaptador (PythonPdfTextExtractor, con pypdf). En un VPS Debian se puede reemplazar por uno que
 * llame a `pdftotext` (poppler-utils) sin tocar ni los parsers ni el importador: solo hay que cuidar que el
 * texto siga conservando los espacios entre columnas, porque Visa y MasterCard se leen por posición.
 */
interface PdfTextExtractor
{
    /** @throws PdfExtractionException si el archivo no existe, no se puede leer, pide contraseña o no tiene texto */
    public function extract(string $path): string;
}
