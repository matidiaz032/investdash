<?php

namespace App\Services\Statements;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Extrae el texto llamando a tools/pdf/extract_text.py (pypdf). Se usa un proceso externo en lugar de una
 * librería PHP porque los resúmenes están cifrados (clave de usuario vacía) y las librerías PHP probadas
 * (smalot/pdfparser) no leen PDF cifrados.
 *
 * Seguridad: los argumentos van como arreglo (nunca por una cadena de shell), así que un nombre de archivo
 * raro no puede inyectar comandos, y el proceso tiene un tiempo máximo.
 */
final class PythonPdfTextExtractor implements PdfTextExtractor
{
    public function __construct(
        private readonly string $python,
        private readonly string $script,
        private readonly int $timeoutSeconds = 30,
    ) {
    }

    public function extract(string $path): string
    {
        if (! is_file($path)) {
            throw new PdfExtractionException("No existe el archivo: {$path}");
        }
        if (! is_file($this->python)) {
            throw new PdfExtractionException(
                "No encuentro el intérprete de Python en '{$this->python}'. Creá el entorno con: "
                . 'python -m venv backend/tools/pdf/.venv && backend/tools/pdf/.venv/Scripts/pip install -r backend/tools/pdf/requirements.txt '
                . '(o definí PDF_PYTHON).'
            );
        }

        $process = new Process([$this->python, $this->script, $path], null, ['PYTHONIOENCODING' => 'utf-8']);
        $process->setTimeout($this->timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new PdfExtractionException("La lectura del PDF superó {$this->timeoutSeconds}s: " . basename($path));
        }

        return match ($process->getExitCode()) {
            0 => $process->getOutput(),
            3 => throw new PdfExtractionException(basename($path) . ': el PDF pide contraseña.'),
            4 => throw new PdfExtractionException(basename($path) . ': el PDF no tiene texto extraíble (¿es una imagen escaneada?).'),
            default => throw new PdfExtractionException(basename($path) . ': ' . trim($process->getErrorOutput() ?: 'falló la extracción de texto.')),
        };
    }
}
