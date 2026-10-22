<?php

namespace Tests\Support;

use App\Services\Statements\PdfExtractionException;
use App\Services\Statements\PdfTextExtractor;

/** Extractor de mentira: devuelve el texto que se le indique (o falla), sin Python ni PDF reales. */
final class FakePdfTextExtractor implements PdfTextExtractor
{
    /** @param  string|\Throwable  $result */
    public function __construct(private string|\Throwable $result)
    {
    }

    public function extract(string $path): string
    {
        if ($this->result instanceof \Throwable) {
            throw $this->result;
        }

        return $this->result;
    }

    public static function failing(string $message): self
    {
        return new self(new PdfExtractionException($message));
    }
}
