<?php

namespace Tests\Feature;

use App\Services\Statements\PdfExtractionException;
use App\Services\Statements\PythonPdfTextExtractor;
use Tests\TestCase;

/** Prueba el adaptador REAL (PHP → proceso Python → pypdf). Se saltea si todavía no se creó el entorno de Python. */
class PdfExtractorTest extends TestCase
{
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function extractor(): PythonPdfTextExtractor
    {
        if (! is_file(config('investdash.pdf.python'))) {
            $this->markTestSkipped('Falta el entorno de Python (backend/tools/pdf/.venv).');
        }

        return new PythonPdfTextExtractor(config('investdash.pdf.python'), config('investdash.pdf.script'), 30);
    }

    private function tempFile(string $content, string $name = 'prueba.pdf'): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'invd' . uniqid();
        mkdir($dir);
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $content);
        $this->tmp[] = $path;

        return $path;
    }

    /** PDF mínimo válido (con tabla xref calculada), sin cifrar y con una línea de texto. */
    private function minimalPdf(string $text): string
    {
        $stream = "BT /F1 12 Tf 20 50 Td ({$text}) Tj ET";
        $objects = [
            '<</Type/Catalog/Pages 2 0 R>>',
            '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            '<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 100]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
            '<</Length ' . strlen($stream) . ">>\nstream\n{$stream}\nendstream",
            '<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf . "trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n{$xref}\n%%EOF\n";
    }

    public function test_it_extracts_the_text_of_a_real_pdf_with_page_markers(): void
    {
        $text = $this->extractor()->extract($this->tempFile($this->minimalPdf('Tu total a pagar es 123')));

        $this->assertStringContainsString('<<<PAGE 1>>>', $text);
        $this->assertStringContainsString('Tu total a pagar es 123', $text);
    }

    public function test_a_file_name_with_spaces_and_shell_characters_is_harmless(): void
    {
        // Los argumentos van como arreglo, no por una línea de shell: no hay forma de inyectar comandos.
        $path = $this->tempFile($this->minimalPdf('hola'), 'a b; echo hackeado & x.pdf');

        $this->assertStringContainsString('hola', $this->extractor()->extract($path));
    }

    public function test_a_file_that_is_not_a_pdf_is_refused_with_a_clear_message(): void
    {
        $this->expectException(PdfExtractionException::class);
        $this->expectExceptionMessage('no se pudo leer el PDF');
        $this->extractor()->extract($this->tempFile('esto no es un pdf'));
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->expectException(PdfExtractionException::class);
        $this->expectExceptionMessage('No existe el archivo');
        $this->extractor()->extract('C:/no/existe.pdf');
    }

    public function test_a_missing_interpreter_explains_how_to_create_it(): void
    {
        $extractor = new PythonPdfTextExtractor('C:/no/hay/python.exe', config('investdash.pdf.script'));

        $this->expectException(PdfExtractionException::class);
        $this->expectExceptionMessage('python -m venv');
        $extractor->extract($this->tempFile($this->minimalPdf('x')));
    }
}
