<?php

namespace App\Http\Controllers;

use App\Services\PwaConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Imagick;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class PwaManifestController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, PwaConfiguration $configuration): JsonResponse
    {
        $locale = $request->query('lang', app()->getLocale());
        $locale = is_string($locale) && array_key_exists($locale, config('app.available_locales')) ? $locale : config('app.fallback_locale');

        return response()->json([
            'id' => '/app/',
            'name' => $configuration->name(),
            'short_name' => $configuration->name(),
            'description' => trans('pwa.description', [], $locale),
            'lang' => $locale,
            'start_url' => '/app/start',
            'scope' => '/app/',
            'display' => 'standalone',
            'background_color' => '#f9fafb',
            'theme_color' => '#007bff',
            'icons' => array_map(fn (int $size): array => [
                'src' => $configuration->iconUrl($size),
                'sizes' => "{$size}x{$size}",
                'type' => 'image/png',
                'purpose' => 'any',
            ], PwaConfiguration::ICON_SIZES),
        ])->header('Cache-Control', 'no-store');
    }

    public function icon(int $size, PwaConfiguration $configuration): Response|BinaryFileResponse
    {
        $headers = ['Content-Type' => 'image/png', 'Cache-Control' => 'no-cache', 'X-Content-Type-Options' => 'nosniff'];
        $path = $configuration->configuredIconPath();

        if ($path !== null) {
            try {
                $contents = Storage::disk()->get($path);
                $icon = is_string($contents) ? $this->resizeIcon($contents, $size) : null;
                if ($icon !== null) {
                    return response($icon, 200, $headers);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return response()->file(public_path(ltrim($configuration->defaultIconUrl($size), '/')), $headers);
    }

    private function resizeIcon(string $contents, int $size): ?string
    {
        $format = match (@getimagesizefromstring($contents)[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_ICO => 'ico',
            default => null,
        };
        if ($format === null) {
            return null;
        }

        $frames = new Imagick;
        $frames->setFormat($format);
        $frames->readImageBlob($contents);

        $largestFrame = 0;
        $largestArea = 0;
        foreach ($frames as $index => $frame) {
            $area = $frame->getImageWidth() * $frame->getImageHeight();
            if ($area > $largestArea) {
                $largestFrame = $index;
                $largestArea = $area;
            }
        }
        $frames->setIteratorIndex($largestFrame);
        $frames->thumbnailImage($size, $size, bestfit: true);

        $canvas = new Imagick;
        $canvas->newImage($size, $size, 'transparent', 'png');
        $canvas->compositeImage(
            $frames,
            Imagick::COMPOSITE_OVER,
            intdiv($size - $frames->getImageWidth(), 2),
            intdiv($size - $frames->getImageHeight(), 2),
        );

        return $canvas->getImageBlob();
    }
}
