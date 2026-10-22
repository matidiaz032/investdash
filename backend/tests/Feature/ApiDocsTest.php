<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * La documentación no puede quedar atrás del código: cada ruta de /api/v1 tiene que estar en docs/openapi.yaml
 * (y al revés, la spec no puede documentar rutas que ya no existen). Si agregás un endpoint, este test falla
 * hasta que lo documentes.
 */
class ApiDocsTest extends TestCase
{
    /** @return list<string>  "GET /availability", ... tal como los declara la spec */
    private function documented(): array
    {
        $out = [];
        $path = null;
        foreach (file(base_path('docs/openapi.yaml')) as $line) {
            if (preg_match('#^  (/[^:]*):\s*$#', $line, $m)) {
                $path = $m[1];
            } elseif ($path !== null && preg_match('#^    (get|post|put|patch|delete):\s*$#', $line, $m)) {
                $out[] = strtoupper($m[1]) . ' ' . $path;
            } elseif (preg_match('#^\S#', $line)) {
                $path = null;                       // terminó la sección paths
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function routes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'api/v1/')) {
                continue;
            }
            $uri = substr($r->uri(), strlen('api/v1'));
            foreach ($r->methods() as $method) {
                if ($method !== 'HEAD') {
                    $out[] = $method . ' ' . $uri;
                }
            }
        }

        return $out;
    }

    public function test_every_api_route_is_documented_and_nothing_extra_is(): void
    {
        $routes = $this->routes();
        $docs = $this->documented();

        $this->assertSame([], array_values(array_diff($routes, $docs)), 'Rutas sin documentar en docs/openapi.yaml');
        $this->assertSame([], array_values(array_diff($docs, $routes)), 'La spec documenta rutas que no existen');
    }

    public function test_the_spec_is_valid_yaml_and_openapi_3_1(): void
    {
        $spec = \Symfony\Component\Yaml\Yaml::parseFile(base_path('docs/openapi.yaml'));

        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertNotEmpty($spec['paths']);
        // Cada operación tiene al menos un tag y un resumen: así el visor las agrupa y se entienden.
        foreach ($spec['paths'] as $path => $ops) {
            foreach ($ops as $method => $op) {
                $this->assertNotEmpty($op['tags'] ?? null, "{$method} {$path} sin tag");
                $this->assertNotEmpty($op['summary'] ?? null, "{$method} {$path} sin summary");
            }
        }
    }

    public function test_the_spec_and_the_viewer_are_served_only_locally(): void
    {
        $this->get('/docs/openapi.yaml')->assertOk()->assertHeader('Content-Type', 'application/yaml; charset=utf-8');
        $this->get('/docs')->assertOk()->assertSee('swagger-ui', false);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/docs')->assertForbidden();
    }
}
