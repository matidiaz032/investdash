<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La API expone datos financieros personales y no tiene autenticación (uso personal, un solo
 * usuario). La defensa es que solo responda a pedidos que vienen de la propia máquina.
 * Para abrirla (por ejemplo detrás de un proxy) hay que activarlo a propósito con
 * INVESTDASH_API_ALLOW_REMOTE=true, y en ese caso conviene sumar autenticación antes.
 */
class RestrictToLocalhost
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('investdash.api_allow_remote') && ! in_array($request->ip(), ['127.0.0.1', '::1'], true)) {
            abort(403, 'Esta API solo responde a pedidos desde localhost.');
        }

        return $next($request);
    }
}
