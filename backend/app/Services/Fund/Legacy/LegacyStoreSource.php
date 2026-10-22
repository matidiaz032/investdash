<?php

namespace App\Services\Fund\Legacy;

/**
 * De dónde sale el store legacy. Es una interfaz para que el importador no
 * dependa del sistema de archivos: en producción lee el JSON, en tests se
 * inyecta uno en memoria (inversión de dependencias).
 */
interface LegacyStoreSource
{
    /** @throws LegacyImportException si no existe o no tiene la forma esperada */
    public function load(): LegacyStore;
}
