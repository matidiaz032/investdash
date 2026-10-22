<?php

namespace App\Services\Calendar;

use App\Models\Holiday;
use App\Models\HolidayCalendar;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Carga calendarios de feriados desde archivos JSON versionados (cada uno con su fuente oficial).
 *
 * No hay feriados escritos en el código ni traídos de memoria: todo entra por acá, con fuente.
 * Idempotente: un calendario con el mismo contenido (sha256) no se toca; si cambió, se reemplaza completo.
 *
 * Validaciones (cualquier error aborta TODO el archivo):
 *  - fuente obligatoria (título y URL https), porque un feriado sin fuente no se puede verificar;
 *  - fechas válidas, dentro del año declarado y sin repetirse;
 *  - si la fuente indica el día de la semana ("1 de enero (jueves)"), tiene que coincidir con el real:
 *    es la forma más barata de detectar una fecha mal transcripta.
 *
 * @phpstan-type Report list<array{year: int, scope: string, action: 'created'|'updated'|'unchanged', days: int}>
 */
final class HolidayImporter
{
    private const SCOPES = ['region', 'city'];
    private const STATUSES = ['official', 'provisional'];
    private const WEEKDAYS = ['lunes' => 1, 'martes' => 2, 'miércoles' => 3, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sábado' => 6, 'sabado' => 6, 'domingo' => 7];

    /** @return list<array{year: int, scope: string, action: string, days: int}> */
    public function import(string $json): array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ! isset($data['year'], $data['calendars']) || ! is_array($data['calendars']) || $data['calendars'] === []) {
            throw new HolidayFormatException('El archivo debe tener { year, calendars: [...] } con al menos un calendario.');
        }
        $year = $data['year'];
        if (! is_int($year) || $year < 2000 || $year > 2100) {
            throw new HolidayFormatException("Año inválido: '" . json_encode($year) . "'.");
        }

        $calendars = [];
        $seenScopes = [];
        foreach ($data['calendars'] as $i => $c) {
            $calendars[] = $this->validate($year, $c, "calendars[{$i}]");
            if (isset($seenScopes[$c['scope']])) {
                throw new HolidayFormatException("calendars[{$i}]: la capa '{$c['scope']}' aparece dos veces para {$year}.");
            }
            $seenScopes[$c['scope']] = true;
        }

        return DB::transaction(fn () => array_map(fn ($c) => $this->persist($year, $c), $calendars));
    }

    /** @return array<string, mixed> calendario validado y normalizado */
    private function validate(int $year, mixed $c, string $where): array
    {
        if (! is_array($c)) {
            throw new HolidayFormatException("{$where}: debe ser un objeto.");
        }
        if (! in_array($c['scope'] ?? null, self::SCOPES, true)) {
            throw new HolidayFormatException("{$where}: scope debe ser region o city.");
        }
        if (! in_array($c['status'] ?? null, self::STATUSES, true)) {
            throw new HolidayFormatException("{$where}: status debe ser official o provisional.");
        }
        foreach (['label'] as $f) {
            if (! is_string($c[$f] ?? null) || trim($c[$f]) === '') {
                throw new HolidayFormatException("{$where}: falta '{$f}'.");
            }
        }
        $src = $c['source'] ?? null;
        if (! is_array($src) || ! is_string($src['title'] ?? null) || trim($src['title']) === '') {
            throw new HolidayFormatException("{$where}: falta source.title (todo feriado necesita su fuente).");
        }
        if (! is_string($src['url'] ?? null) || ! str_starts_with($src['url'], 'https://')) {
            throw new HolidayFormatException("{$where}: source.url debe ser una URL https.");
        }
        $published = $src['published'] ?? null;
        if ($published !== null && ! $this->isDate($published)) {
            throw new HolidayFormatException("{$where}: source.published inválida '{$published}'.");
        }
        if ($c['status'] === 'official' && $published === null) {
            throw new HolidayFormatException("{$where}: un calendario oficial necesita source.published (fecha de publicación).");
        }
        if (! is_array($c['days'] ?? null) || $c['days'] === []) {
            throw new HolidayFormatException("{$where}: days no puede estar vacío.");
        }

        $seen = [];
        $days = [];
        foreach ($c['days'] as $j => $d) {
            $at = "{$where}.days[{$j}]";
            $date = $d['date'] ?? null;
            if (! is_string($date) || ! $this->isDate($date)) {
                throw new HolidayFormatException("{$at}: fecha inválida '" . json_encode($date) . "'.");
            }
            if ((int) substr($date, 0, 4) !== $year) {
                throw new HolidayFormatException("{$at}: {$date} no pertenece al año {$year}.");
            }
            if (isset($seen[$date])) {
                throw new HolidayFormatException("{$at}: {$date} está repetida.");
            }
            $seen[$date] = true;
            if (! is_string($d['name'] ?? null) || trim($d['name']) === '') {
                throw new HolidayFormatException("{$at}: falta el nombre.");
            }
            if (isset($d['weekday'])) {
                $declared = self::WEEKDAYS[mb_strtolower((string) $d['weekday'])] ?? null;
                if ($declared === null) {
                    throw new HolidayFormatException("{$at}: día de la semana desconocido '{$d['weekday']}'.");
                }
                $real = (int) (new DateTimeImmutable($date))->format('N');
                if ($declared !== $real) {
                    throw new HolidayFormatException("{$at}: la fuente dice que {$date} es {$d['weekday']} pero es " . array_search($real, ['lunes' => 1, 'martes' => 2, 'miércoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sábado' => 6, 'domingo' => 7], true) . '. ¿Fecha mal transcripta?');
                }
            }
            $days[] = ['date' => $date, 'name' => trim($d['name'])];
        }
        usort($days, fn ($a, $b) => $a['date'] <=> $b['date']);

        return [
            'scope' => $c['scope'],
            'status' => $c['status'],
            'label' => trim($c['label']),
            'source_title' => trim($src['title']),
            'source_url' => $src['url'],
            'published_on' => $published,
            'cross_check' => isset($src['cross_check']) ? trim((string) $src['cross_check']) : null,
            'days' => $days,
        ];
    }

    /** @param  array<string, mixed>  $c */
    private function persist(int $year, array $c): array
    {
        $sha = hash('sha256', json_encode($c, JSON_UNESCAPED_UNICODE));
        $existing = HolidayCalendar::query()->where('year', $year)->where('scope', $c['scope'])->first();

        if ($existing !== null && $existing->content_sha256 === $sha) {
            return ['year' => $year, 'scope' => $c['scope'], 'action' => 'unchanged', 'days' => count($c['days'])];
        }

        $attrs = [
            'label' => $c['label'], 'status' => $c['status'], 'source_title' => $c['source_title'], 'source_url' => $c['source_url'],
            'published_on' => $c['published_on'], 'cross_check' => $c['cross_check'], 'content_sha256' => $sha, 'loaded_at' => now(),
        ];

        if ($existing === null) {
            $calendar = HolidayCalendar::query()->create(['year' => $year, 'scope' => $c['scope']] + $attrs);
        } else {
            $existing->update($attrs);
            $existing->holidays()->delete();   // se reemplaza completo: no quedan fechas viejas colgadas
            $calendar = $existing;
        }

        Holiday::query()->insert(array_map(fn ($d) => ['holiday_calendar_id' => $calendar->id] + $d, $c['days']));

        return ['year' => $year, 'scope' => $c['scope'], 'action' => $existing === null ? 'created' : 'updated', 'days' => count($c['days'])];
    }

    private function isDate(string $s): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
