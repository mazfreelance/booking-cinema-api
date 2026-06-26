<?php

use App\Http\Responses\ApiResponse;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
 * Machine-readable OpenAPI specification.
 *
 * Serves the spec generated from the in-code l5-swagger annotations so the
 * published document matches deployed behaviour with zero discrepancies.
 * The pre-generated file is streamed directly (no per-request generation) to
 * stay well within the 2000ms budget.
 *
 * if the specification cannot be read/served, return a 503 "unavailable"
 * error envelope. This failure is isolated to the documentation endpoint — all
 * functional API endpoints remain operational.
 */
Route::get('/openapi.json', function () {
    try {
        $docsDir  = config('l5-swagger.defaults.paths.docs');
        $jsonFile = config('l5-swagger.documentations.default.paths.docs_json', 'openapi.json');
        $specPath = rtrim((string) $docsDir, '/\\').DIRECTORY_SEPARATOR.$jsonFile;

        if (! is_file($specPath) || ! is_readable($specPath)) {
            throw new RuntimeException('The OpenAPI specification file is not available.');
        }

        $contents = file_get_contents($specPath);

        if ($contents === false || $contents === '') {
            throw new RuntimeException('The OpenAPI specification could not be read.');
        }

        // Validate it is well-formed JSON before serving (guards against a
        // partially written / corrupt spec file).
        json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return response($contents, 200, [
            'Content-Type'  => 'application/json',
            'Cache-Control' => 'no-cache',
        ]);
    } catch (\Throwable $e) {
        return ApiResponse::error(
            code: 'DOCUMENTATION_UNAVAILABLE',
            category: 'unavailable',
            message: 'The API documentation specification is currently unavailable.',
        );
    }
})->name('openapi.json');
