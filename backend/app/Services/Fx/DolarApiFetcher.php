<?php

namespace App\Services\Fx;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Dólar oficial desde dolarapi.com (Dolarito devuelve 403, por eso no se usa). */
final class DolarApiFetcher implements FxRateFetcher
{
    public function __construct(private readonly string $url, private readonly int $timeoutSeconds = 10, private readonly ?string $caBundle = null)
    {
    }

    public function fetch(): array
    {
        try {
            $res = Http::timeout($this->timeoutSeconds)->acceptJson()
                // PHP en Windows suele venir sin certificados raíz: FX_CA_BUNDLE apunta a un cacert.pem (nunca se desactiva la verificación).
                ->withOptions($this->caBundle ? ['verify' => $this->caBundle] : [])
                ->get($this->url);
        } catch (ConnectionException $e) {
            throw new FxUnavailableException('No se pudo conectar con la fuente de cotización: ' . $e->getMessage());
        }
        if (! $res->successful()) {
            throw new FxUnavailableException("La fuente de cotización respondió {$res->status()}.");
        }

        $buy = $res->json('compra');
        $sell = $res->json('venta');
        // Se valida la forma y que sea creíble: una respuesta rara no debe terminar valuando tus ingresos.
        if (! is_numeric($buy) || ! is_numeric($sell) || $buy <= 0 || $sell <= 0 || $buy > $sell * 1.5 || $sell > $buy * 1.5) {
            throw new FxUnavailableException('La fuente de cotización devolvió datos inválidos.');
        }

        return ['buy' => number_format((float) $buy, 4, '.', ''), 'sell' => number_format((float) $sell, 4, '.', '')];
    }
}
