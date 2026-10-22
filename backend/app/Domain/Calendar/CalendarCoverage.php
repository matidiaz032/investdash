<?php

namespace App\Domain\Calendar;

/**
 * Qué tan confiable es el calendario de feriados de un año.
 *
 * Official    todas las capas (Comunidad + ciudad) cargadas desde fuente oficial.
 * Provisional hay una capa cargada pero todavía no oficial (p. ej. fiestas locales aprobadas por el
 *             Pleno que aún no salieron en el BOCM).
 * Missing     falta al menos una capa: contar días hábiles sería adivinar, y no se hace.
 */
enum CalendarCoverage: string
{
    case Official = 'official';
    case Provisional = 'provisional';
    case Missing = 'missing';
}
