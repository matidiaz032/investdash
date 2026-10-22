<?php

namespace App\Services\Fx;

use RuntimeException;

/** No hay cotización utilizable (nunca se cargó, o la fuente automática falló). */
final class FxUnavailableException extends RuntimeException
{
}
