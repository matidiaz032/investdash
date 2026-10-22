<?php

namespace App\Services\Fund;

use RuntimeException;

/** El cliente escribió sobre una revisión vieja: otra pestaña o navegador guardó antes. */
final class FundRevisionConflict extends RuntimeException
{
}
