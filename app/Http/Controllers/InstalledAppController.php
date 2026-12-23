<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Lifnaio\LifnaUi\ServiceWorker;

/** What a browser needs to install Lifna Cloud and show its notifications. Public, because browsers fetch both without a session. */
class InstalledAppController extends Controller
{
    private const string CANVAS = '#f6f6f7';

    public function manifest(): JsonResponse
    {
        $icon = fn (int $size, string $purpose): array => ['src' => "/images/app/cloud-{$size}.png", 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => $purpose];

        return response()->json([
            // Browsers tell installed apps apart by this, so it must never change, even if the start page does.
            'id' => '/lifna-cloud',
            'name' => 'Lifna Cloud',
            'short_name' => 'Lifna Cloud',
            'description' => 'Managed Drupal hosting.',
            'start_url' => route('sites.index', absolute: false),
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => self::CANVAS,
            'theme_color' => self::CANVAS,
            'icons' => [$icon(192, 'any'), $icon(512, 'any'), $icon(192, 'maskable'), $icon(512, 'maskable')],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600', 'X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_SLASHES);
    }

    public function serviceWorker(): Response
    {
        return response(ServiceWorker::script([
            'name' => 'Lifna Cloud',
            'icon' => '/images/app/cloud-192.png',
            'badge' => '/images/app/cloud-badge-96.png',
            'home' => route('sites.index', absolute: false),
        ]), 200, ServiceWorker::HEADERS);
    }
}
