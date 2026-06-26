<?php

/**
 * Task 18.2 – Documentation integration / smoke tests.
 *
 * Validates:
 * GET /openapi.json returns a valid, machine-readable OpenAPI document
 *           and that document describes every exposed endpoint.
 * GET /docs serves the interactive Swagger UI page.
 * When the specification cannot be served, /openapi.json returns a
 *           "documentation unavailable" error envelope while functional
 *           endpoints stay operational.
 * The published spec covers every registered API route (method + path)
 *           with zero discrepancies between routes and documented paths.
 *
 * These are example/integration (smoke) tests, not property tests.
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

// ──────────────────────────────────────────────────────────────────────────────
// Helpers
// ──────────────────────────────────────────────────────────────────────────────

/**
 * Absolute path to the generated OpenAPI specification, resolved exactly the
 * way the GET /openapi.json route resolves it.
 */
function openApiSpecPath(): string
{
    $docsDir  = config('l5-swagger.defaults.paths.docs');
    $jsonFile = config('l5-swagger.documentations.default.paths.docs_json', 'openapi.json');

    return rtrim((string) $docsDir, '/\\').DIRECTORY_SEPARATOR.$jsonFile;
}

/**
 * Ensure the OpenAPI specification has been generated from the in-code
 * annotations before exercising the documentation endpoints.
 */
function ensureOpenApiSpecGenerated(): void
{
    if (! is_file(openApiSpecPath())) {
        Artisan::call('l5-swagger:generate');
    }
}

/**
 * Routes that are intentionally excluded from the OpenAPI coverage assertion.
 *
 * These are framework / documentation / health infrastructure endpoints, not
 * functional API endpoints, so they are not part of the published contract:
 *   - "/"                              welcome page
 *   - "up"                             Laravel health probe
 *   - "openapi.json", "docs*"          the documentation surface itself
 *   - "api/oauth2-callback"            l5-swagger OAuth2 callback
 *   - "_ignition/*"                    debug tooling
 *   - "broadcasting/auth"             broadcast auth handshake
 *
 * Every functional endpoint lives under the "api/v1" prefix, so the coverage
 * check simply targets that prefix.
 */
function isDocumentedApiRoute(string $uri): bool
{
    return str_starts_with($uri, 'api/v1/') || $uri === 'api/v1';
}

beforeEach(function () {
    ensureOpenApiSpecGenerated();
});

// ──────────────────────────────────────────────────────────────────────────────
// machine-readable OpenAPI document
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /openapi.json – machine-readable specification', function () {
    it('returns HTTP 200 with a JSON content type', function () {
        $response = $this->get('/openapi.json');

        $response->assertStatus(200);
        expect($response->headers->get('Content-Type'))->toContain('application/json');
    });

    it('serves a well-formed JSON document', function () {
        $body = $this->get('/openapi.json')->getContent();

        $decoded = json_decode($body, true);

        expect(json_last_error())->toBe(JSON_ERROR_NONE);
        expect($decoded)->toBeArray();
    });

    it('contains the required top-level OpenAPI keys', function () {
        $spec = $this->get('/openapi.json')->json();

        expect($spec)->toHaveKeys(['openapi', 'info', 'paths']);
        expect($spec['info'])->toHaveKey('title');
        expect($spec['paths'])->toBeArray()->not->toBeEmpty();
    });

    it('declares a supported OpenAPI version', function () {
        $spec = $this->get('/openapi.json')->json();

        expect($spec['openapi'])->toMatch('/^3\.\d+\.\d+$/');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// / the spec covers every registered API route (zero discrepancy)
// ──────────────────────────────────────────────────────────────────────────────

describe('OpenAPI coverage of registered routes', function () {
    it('documents every registered api/v1 route with its HTTP method', function () {
        $spec = $this->get('/openapi.json')->json();

        // The spec declares "/api/v1" as the server base URL, so documented
        // path keys are relative to it (e.g. "/movies/{id}"). Reconstruct the
        // full path for each documented operation: serverBase + pathKey.
        $serverBase = rtrim($spec['servers'][0]['url'] ?? '', '/');

        $documented = [];
        foreach ($spec['paths'] as $pathKey => $operations) {
            $fullPath = $serverBase.$pathKey; // e.g. "/api/v1/movies/{movieId}"
            foreach (array_keys($operations) as $method) {
                $documented[] = strtolower($method).' '.$fullPath;
            }
        }

        // Collect the registered functional routes (method + normalized path).
        $registered = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => isDocumentedApiRoute($route->uri()))
            ->flatMap(function ($route) {
                $path = '/'.ltrim($route->uri(), '/'); // "/api/v1/movies/{movieId}"

                return collect($route->methods())
                    // HEAD is implied by GET; OpenAPI does not document it.
                    ->reject(fn ($method) => in_array($method, ['HEAD', 'OPTIONS'], true))
                    ->map(fn ($method) => strtolower($method).' '.$path)
                    ->all();
            })
            ->unique()
            ->values();

        // Guard: make sure we actually discovered the functional surface.
        expect($registered)->not->toBeEmpty();

        // Every registered route must appear in the documented set.
        $missing = $registered->reject(fn ($entry) => in_array($entry, $documented, true))->values()->all();

        expect($missing)->toBe(
            [],
            'OpenAPI spec is missing these registered routes: '.implode(', ', $missing)
        );
    });

    it('does not document phantom api/v1 paths that are not registered routes', function () {
        $spec = $this->get('/openapi.json')->json();

        $serverBase = rtrim($spec['servers'][0]['url'] ?? '', '/');

        $documented = [];
        foreach ($spec['paths'] as $pathKey => $operations) {
            $fullPath = $serverBase.$pathKey;
            foreach (array_keys($operations) as $method) {
                $documented[] = strtolower($method).' '.$fullPath;
            }
        }

        $registered = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => isDocumentedApiRoute($route->uri()))
            ->flatMap(function ($route) {
                $path = '/'.ltrim($route->uri(), '/');

                return collect($route->methods())
                    ->reject(fn ($method) => in_array($method, ['HEAD', 'OPTIONS'], true))
                    ->map(fn ($method) => strtolower($method).' '.$path)
                    ->all();
            })
            ->unique()
            ->values()
            ->all();

        $phantom = collect($documented)->reject(fn ($entry) => in_array($entry, $registered, true))->values()->all();

        expect($phantom)->toBe(
            [],
            'OpenAPI spec documents paths with no matching route: '.implode(', ', $phantom)
        );
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// interactive documentation page
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /docs – interactive Swagger UI', function () {
    it('renders the Swagger UI page', function () {
        $response = $this->get('/docs');

        $response->assertStatus(200);

        $html = $response->getContent();

        // Swagger UI markers present in the rendered interface.
        expect($html)->toContain('swagger-ui');
        expect($html)->toContain('SwaggerUIBundle');
    });
});

// ──────────────────────────────────────────────────────────────────────────────
// degraded mode: documentation unavailable, functional endpoints live
// ──────────────────────────────────────────────────────────────────────────────

describe('GET /openapi.json – degraded mode', function () {
    it('returns a 503 unavailable error envelope when the spec cannot be served, while functional endpoints stay operational', function () {
        $specPath = openApiSpecPath();
        $backup   = $specPath.'.bak';

        // Temporarily make the spec file unavailable.
        expect(is_file($specPath))->toBeTrue();
        File::move($specPath, $backup);

        try {
            $response = $this->get('/openapi.json');

            // Documentation endpoint reports unavailable (503) with the error envelope.
            $response->assertStatus(503);
            $response->assertJsonPath('error.category', 'unavailable');
            $response->assertJsonPath('error.code', 'DOCUMENTATION_UNAVAILABLE');
            expect($response->json('error.message'))->toBeString()->not->toBeEmpty();

            // Functional endpoints remain operational despite docs being down.
            $this->getJson('/api/v1/movies')->assertStatus(200);
            $this->get('/up')->assertStatus(200);
        } finally {
            // Always restore the spec so subsequent tests/runs are unaffected.
            if (is_file($backup)) {
                File::move($backup, $specPath);
            }
        }
    });
});
