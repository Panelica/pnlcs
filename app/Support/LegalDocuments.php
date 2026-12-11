<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Legal-document metadata a theme may add to the built-in set.
 *
 * The documents themselves stay in Blade views, versioned with the code or
 * with the theme. A theme that publishes another language names it in
 * theme.json under "legal": the extra locales, the effective date and the
 * title/description for each document. Nothing here executes theme code; the
 * file is JSON and malformed entries are ignored.
 */
final class LegalDocuments
{
    /** @var array<string, mixed>|null */
    private static ?array $theme = null;

    /**
     * The "legal" block of the active theme's theme.json.
     *
     * @return array<string, mixed>
     */
    public static function theme(): array
    {
        if (self::$theme !== null) {
            return self::$theme;
        }

        try {
            $slug = trim((string) Setting::get('active_theme_slug', 'panelica'));
            if ($slug === '' || preg_match('/^[A-Za-z0-9._-]+$/', $slug) !== 1) {
                return self::$theme = [];
            }

            $path = base_path('themes/'.$slug.'/theme.json');
            $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $legal = is_array($json) && is_array($json['legal'] ?? null) ? $json['legal'] : [];

            return self::$theme = $legal;
        } catch (\Throwable) {
            return self::$theme = [];
        }
    }

    /**
     * Merge a theme's extra locale entries into the built-in documents.
     *
     * Only existing slugs are extended: a theme cannot add a route by naming
     * a new document, and a locale entry without a title and a description is
     * ignored.
     *
     * @param  array<string, array<string, mixed>>  $documents
     * @param  array<string, mixed>  $theme
     * @return array<string, array<string, mixed>>
     */
    public static function merge(array $documents, array $theme): array
    {
        $extra = $theme['documents'] ?? null;
        if (! is_array($extra)) {
            return $documents;
        }

        foreach ($extra as $slug => $locales) {
            if (! is_string($slug) || ! isset($documents[$slug]) || ! is_array($locales)) {
                continue;
            }
            foreach ($locales as $locale => $meta) {
                if (! is_string($locale) || preg_match('/^[a-z]{2}(?:[-_][A-Za-z]{2,4})?$/', $locale) !== 1) {
                    continue;
                }
                if (! is_array($meta) || ! isset($meta[0], $meta[1])) {
                    continue;
                }
                $documents[$slug][$locale] = [(string) $meta[0], (string) $meta[1]];
            }
        }

        return $documents;
    }

    /**
     * The locale to render: the visitor's when the theme declares it and the
     * documents can answer, Turkish for a Turkish reader, English otherwise.
     *
     * @param  array<string, mixed>  $theme
     */
    public static function locale(string $appLocale, array $theme): string
    {
        $declared = $theme['locales'] ?? [];
        if (is_array($declared) && in_array($appLocale, $declared, true)) {
            return $appLocale;
        }

        return $appLocale === 'tr' ? 'tr' : 'en';
    }

    /**
     * The theme's effective date when it is a date, the built-in one otherwise.
     *
     * @param  array<string, mixed>  $theme
     */
    public static function revised(string $default, array $theme): string
    {
        $revised = trim((string) ($theme['revised'] ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $revised) === 1 ? $revised : $default;
    }
}
