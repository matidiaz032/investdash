<?php

namespace App\Domain\Inflation;

enum TrendStatus: string
{
    case Ok = 'ok';                          // hay datos suficientes y la tasa es creíble
    case Insufficient = 'insufficient';      // faltan meses o una de las dos ventanas está en cero
    case Implausible = 'implausible';        // la cuenta da, pero la tasa es tan extrema que casi seguro es otra cosa (un gasto único)
}
