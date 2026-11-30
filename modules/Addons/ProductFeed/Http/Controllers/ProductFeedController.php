<?php

namespace Modules\Addons\ProductFeed\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AddonSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Modules\Addons\ProductFeed\Services\ProductFeed;

/**
 * GET /feed/products.json: the public catalogue as JSON, for a website that
 * prints the store's prices. No login; the answer is the same for everyone and
 * is cached for the minutes set on the addon.
 */
class ProductFeedController extends Controller
{
    public function products(Request $request, ProductFeed $feed): JsonResponse
    {
        $validated = $request->validate([
            'group' => ['nullable', 'string', 'max:255'],
            'product' => ['nullable', 'string', 'max:255'],
            'lang' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2}(-[a-z]{2})?$/'],
        ]);

        $language = isset($validated['lang']) && File::isDirectory(lang_path($validated['lang'])) ? $validated['lang'] : null;
        $minutes = max(0, (int) AddonSetting::getSetting(ProductFeed::ADDON, 'cache_minutes', 10));
        $key = 'productfeed:'.sha1(json_encode([$validated['group'] ?? null, $validated['product'] ?? null, $language]));

        $build = function () use ($feed, $validated, $language): array {
            $previous = app()->getLocale();
            if ($language !== null) {
                app()->setLocale($language);
            }

            try {
                return ['generated_at' => now()->toIso8601String()]
                    + $feed->build($validated['group'] ?? null, $validated['product'] ?? null, $language);
            } finally {
                app()->setLocale($previous);
            }
        };

        $data = $minutes > 0 ? Cache::remember($key, now()->addMinutes($minutes), $build) : $build();

        return response()->json($data, 200, $this->corsHeaders($request) + [
            'Cache-Control' => 'public, max-age='.($minutes * 60),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The origins allowed to read the feed from a browser. A site that builds
     * its pages on the server needs none of this; JavaScript on another domain
     * does.
     *
     * @return array<string, string>
     */
    private function corsHeaders(Request $request): array
    {
        $allowed = ProductFeed::listSetting('allowed_origins');
        $origin = (string) $request->headers->get('Origin', '');

        if (in_array('*', $allowed, true)) {
            return ['Access-Control-Allow-Origin' => '*'];
        }

        if ($origin !== '' && in_array(rtrim($origin, '/'), array_map(fn (string $value) => rtrim($value, '/'), $allowed), true)) {
            return ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin'];
        }

        return [];
    }
}
