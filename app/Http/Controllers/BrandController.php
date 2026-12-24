<?php

namespace App\Http\Controllers;

use App\Support\Brand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrandController extends Controller
{
    public function logo(): StreamedResponse|RedirectResponse
    {
        if (! Brand::hasLogo()) {
            return redirect(asset('icons/icon-192.png'));
        }

        $path = (string) Brand::company()?->logo_path;

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function manifest(): JsonResponse
    {
        $name = Brand::name();
        $icons = Brand::hasLogo()
            ? [
                ['src' => Brand::iconUrl(), 'sizes' => '192x192', 'purpose' => 'any'],
                ['src' => Brand::iconUrl(), 'sizes' => '512x512', 'purpose' => 'any'],
            ]
            : [
                ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ];

        return response()->json([
            'id' => '/',
            'name' => $name,
            'short_name' => $name,
            'description' => $name,
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => '#E10613',
            'orientation' => 'portrait-primary',
            'icons' => $icons,
        ], 200, ['Content-Type' => 'application/manifest+json']);
    }
}
