<?php

namespace App\Services\Fund\Legacy;

final class JsonFileLegacyStoreSource implements LegacyStoreSource
{
    public function __construct(private readonly string $path)
    {
    }

    public function load(): LegacyStore
    {
        if (! is_file($this->path)) {
            throw new LegacyImportException("No existe el archivo legacy: {$this->path}");
        }

        $raw = file_get_contents($this->path);
        if ($raw === false) {
            throw new LegacyImportException("No se pudo leer: {$this->path}");
        }

        return self::parse($raw);
    }

    /** Separado de load() para poder probarlo sin tocar disco. */
    public static function parse(string $raw): LegacyStore
    {
        $data = json_decode($raw, true);
        if (! is_array($data) || ! isset($data['rev'], $data['state']) || ! is_array($data['state'])) {
            throw new LegacyImportException('El JSON legacy no tiene la forma { rev, state }.');
        }
        foreach (['settings', 'contributions', 'balances'] as $section) {
            if (! isset($data['state'][$section]) || ! is_array($data['state'][$section])) {
                throw new LegacyImportException("Falta state.{$section} en el JSON legacy.");
            }
        }

        return new LegacyStore((int) $data['rev'], hash('sha256', $raw), $raw, $data['state']);
    }
}
