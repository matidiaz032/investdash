<?php

namespace App\Services\Ledger;

use RuntimeException;

/** El archivo de origen no tiene el formato esperado. El mensaje indica la línea. */
class SourceFormatException extends RuntimeException
{
}
