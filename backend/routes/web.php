<?php

use App\Http\Middleware\RestrictToLocalhost;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Documentación de la API: la especificación OpenAPI (docs/openapi.yaml) y un visor Swagger UI.
// Mismo resguardo que la API: solo desde la propia máquina.
Route::middleware(RestrictToLocalhost::class)->group(function () {
    Route::get('/docs/openapi.yaml', fn () => response()->file(base_path('docs/openapi.yaml'), ['Content-Type' => 'application/yaml; charset=utf-8']));
    Route::get('/docs', fn () => response(<<<'HTML'
        <!doctype html>
        <html lang="es">
        <head>
          <meta charset="utf-8">
          <meta name="viewport" content="width=device-width, initial-scale=1">
          <title>InvestDash API</title>
          <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui.css">
        </head>
        <body>
          <div id="swagger"></div>
          <script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
          <script>SwaggerUIBundle({ url: '/docs/openapi.yaml', dom_id: '#swagger', docExpansion: 'none', tryItOutEnabled: false });</script>
        </body>
        </html>
        HTML));
});
