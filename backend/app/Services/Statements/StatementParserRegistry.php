<?php

namespace App\Services\Statements;

use App\Domain\Statements\ParsedStatement;

/** Elige el parser que corresponde a un texto y lo ejecuta. Los parsers entran por constructor (inyección). */
final class StatementParserRegistry
{
    /** @param  list<StatementParser>  $parsers */
    public function __construct(private readonly array $parsers)
    {
    }

    public function parse(string $text): ParsedStatement
    {
        foreach ($this->parsers as $parser) {
            if ($parser->supports($text)) {
                return $parser->parse($text);
            }
        }

        throw new StatementParseException('No reconozco este resumen: no es de Naranja X, Visa ni MasterCard (o cambió el formato).');
    }
}
