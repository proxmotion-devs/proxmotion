<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class OpenApiSpecTest extends TestCase
{
    public function test_openapi_yaml_is_valid_and_matches_api_v1_routes(): void
    {
        $path = dirname(base_path()).'/docs/api/openapi.yaml';
        $this->assertFileExists($path);

        $spec = Yaml::parseFile($path);

        $this->assertIsArray($spec);
        $this->assertStringStartsWith('3.1.', (string) ($spec['openapi'] ?? ''));
        $this->assertIsArray($spec['paths'] ?? null);

        $specOps = [];
        $methods = ['get', 'post', 'put', 'patch', 'delete'];

        foreach ($spec['paths'] as $uri => $operations) {
            $this->assertIsArray($operations);

            foreach ($methods as $method) {
                if (isset($operations[$method])) {
                    $specOps[] = strtoupper($method).' '.$uri;
                }
            }
        }

        $routeOps = [];

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $normalized = substr($uri, strlen('api/v1'));

            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }

                $routeOps[] = $method.' '.$normalized;
            }
        }

        sort($specOps);
        sort($routeOps);

        $this->assertSame($routeOps, $specOps);

        // Verify every internal component $ref resolves cleanly.
        $refs = $this->collectRefs($spec);
        $this->assertNotEmpty($refs);

        foreach ($refs as $ref) {
            if (! str_starts_with($ref, '#/')) {
                continue;
            }

            $node = $spec;

            foreach (explode('/', substr($ref, 2)) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                $this->assertIsArray($node, "Unresolved OpenAPI ref {$ref}");
                $this->assertArrayHasKey($segment, $node, "Unresolved OpenAPI ref {$ref}");
                $node = $node[$segment];
            }
        }
    }

    /**
     * @param  array<mixed>  $node
     * @return list<string>
     */
    private function collectRefs(array $node): array
    {
        $refs = [];

        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                $refs[] = $value;
            } elseif (is_array($value)) {
                $refs = [...$refs, ...$this->collectRefs($value)];
            }
        }

        return $refs;
    }
}
