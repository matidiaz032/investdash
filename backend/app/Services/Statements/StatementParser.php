<?php

namespace App\Services\Statements;

use App\Domain\Statements\ParsedStatement;

/**
 * Lee el TEXTO de un resumen de un emisor y lo convierte en una propuesta (ParsedStatement).
 *
 * Los parsers son funciones puras: texto adentro, objeto afuera, sin PDF, sin base de datos y sin
 * "hoy". Por eso se prueban con texto pegado en el test. Si no encuentran un dato obligatorio
 * lanzan StatementParseException con un mensaje claro en vez de inventar un valor.
 */
interface StatementParser
{
    /** ¿Este texto parece un resumen de mi emisor? */
    public function supports(string $text): bool;

    /** @throws StatementParseException */
    public function parse(string $text): ParsedStatement;
}
