<?php

namespace Mia\ImageRenderer;

use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;
use Statamic\Fields\Value;

class CloudflareImage
{
    public static function resolveAsset($source): ?Asset
    {
        if ($source instanceof Value) {
            $source = $source->value();
        }
        if (is_array($source)) {
            return self::resolveAsset($source['src'] ?? reset($source));
        }
        if ($source instanceof Asset) {
            return $source;
        }
        if (!is_string($source) || $source === '') {
            return null;
        }

        $url = parse_url($source);
        foreach (['cloudflare_url', 'legacy_imgix_url'] as $setting) {
            $base = parse_url(config("statamic-image-renderer.$setting") ?? '');
            if (!isset($url['host'], $base['host']) || strcasecmp($url['host'], $base['host']) !== 0) {
                continue;
            }

            $prefix = rtrim($base['path'] ?? '', '/') . '/';
            $path = $url['path'] ?? '';
            if (!str_starts_with($path, $prefix)) {
                continue;
            }

            $key = rawurldecode(substr($path, strlen($prefix)));
            if ($key === '' || str_starts_with($key, 'cdn-cgi/')) {
                return null;
            }

            return AssetFacade::find(config('statamic-image-renderer.cloudflare_container', 's3') . '::' . $key);
        }

        return AssetFacade::find($source);
    }

    private static function canTransform(Asset $asset): bool
    {
        return $asset->container()->diskHandle() === config('statamic-image-renderer.cloudflare_disk', 's3')
            && (bool) config('statamic-image-renderer.cloudflare_url')
            && (bool) $asset->url()
            && in_array(strtolower($asset->extension()), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'tif', 'tiff', 'heic'], true);
    }

    public static function srcset(Asset $asset, array $widths, $ratio, string $cropMode): string
    {
        if (!self::canTransform($asset)) {
            return $asset->url() ?? '';
        }

        $candidates = [];
        foreach ($widths as $width) {
            $height = $ratio ? max(1, (int) round($width / $ratio)) : null;
            $candidates[] = self::transform($asset, $width, $height, $cropMode) . " {$width}w";
        }
        return implode(', ', $candidates);
    }

    public static function url(Asset $asset, int $width, ?int $height = null): string
    {
        return self::canTransform($asset)
            ? self::transform($asset, $width, $height, 'default')
            : ($asset->url() ?? '');
    }

    private static function transform(Asset $asset, int $width, ?int $height, string $cropMode): string
    {
        $options = ["width={$width}", 'quality=90', 'format=auto'];
        if ($height !== null) {
            $options[] = "height={$height}";
            $options[] = 'fit=cover';

            $crop = self::cropOptions($asset, $width / $height, $cropMode);
            if ($crop !== null) {
                $options[] = $crop;
            }
        }

        $source = ltrim($asset->resolvedPath(), '/');
        $path = implode('/', array_map('rawurlencode', explode('/', $source)));

        return rtrim(config('statamic-image-renderer.cloudflare_url'), '/') . '/cdn-cgi/image/' . implode(',', $options) . '/' . $path;
    }

    private static function cropOptions(Asset $asset, float $targetRatio, string $cropMode): ?string
    {
        if ($cropMode === 'faces') {
            return 'gravity=face';
        }

        $focus = $asset->data()->get('focus');
        if (!is_string($focus) || !preg_match('/^(\d+(?:\.\d+)?)-(\d+(?:\.\d+)?)(?:-|$)/', $focus, $matches)) {
            return null;
        }

        $x = min(1, (float) $matches[1] / 100);
        $y = min(1, (float) $matches[2] / 100);
        [$sourceWidth, $sourceHeight] = $asset->dimensions();
        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            return "gravity={$x}x{$y}";
        }

        // Center the crop on the stored focal point and clamp it to the original image.
        $sourceRatio = $sourceWidth / $sourceHeight;
        $cropWidth = min(1, $targetRatio / $sourceRatio);
        $cropHeight = min(1, $sourceRatio / $targetRatio);
        $left = max(0, min($x - $cropWidth / 2, 1 - $cropWidth));
        $top = max(0, min($y - $cropHeight / 2, 1 - $cropHeight));
        $trim = array_map(fn ($value) => number_format(max(0, $value), 6, '.', ''), [
            $top, 1 - $left - $cropWidth, 1 - $top - $cropHeight, $left,
        ]);

        return $trim === array_fill(0, 4, '0.000000') ? null : 'trim=' . implode(';', $trim);
    }
}
