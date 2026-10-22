<?php

namespace App\Services\Fund\Legacy;

/** Contenido ya leído y validado del data/investdash.json del frontend viejo. */
final readonly class LegacyStore
{
    /**
     * @param  array<string, mixed>  $state  el objeto `state` del archivo
     */
    public function __construct(
        public int $rev,
        public string $sha256,
        public string $raw,
        public array $state,
    ) {
    }
}
