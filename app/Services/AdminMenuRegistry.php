<?php

namespace App\Services;

use App\Contracts\AdminMenuProvider;
use App\Enums\AdminMenuLocation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

class AdminMenuRegistry
{
    /** A Font Awesome icon name, the only form an entry's `icon` may take. */
    private const ICON = '/^fa-[a-z0-9]+(-[a-z0-9]+)*$/';

    private const DEFAULT_ICON = 'fa-puzzle-piece';

    /** Badge colours the sidebar stylesheet has besides its default. */
    private const BADGE_STYLES = ['warning', 'info'];

    public function __construct(private AddonManager $addons) {}

    /**
     * Entries by menu location. An entry that asked for a sidebar section also
     * carries `sidebar` and `icon`; a child with a count carries `badge` and,
     * when it named one, `badge_style`.
     *
     * @return array<string, array<int, array{label: string, url: string, children: array<int, array{label: string, url: string, badge?: int, badge_style?: string}>, sidebar?: true, icon?: string}>>
     */
    public function all(): array
    {
        $items = [];
        $seen = [];

        foreach ($this->addons->all() as $name => $addon) {
            if (! $this->addons->isActive($name)) {
                continue;
            }

            try {
                $entries = $addon instanceof AdminMenuProvider
                    ? $addon->adminMenu()
                    : $this->legacyEntries($addon->sidebar());
            } catch (Throwable $e) {
                Log::error("Addon {$name}: menu entries failed, the addon is skipped — ".$e->getMessage());

                continue;
            }

            foreach ((array) $entries as $entry) {
                $item = $this->item($entry, $name);
                if ($item === null) {
                    continue;
                }

                $location = $item['location'];
                unset($item['location']);

                $key = $location.'|'.$item['url'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $items[$location][] = $item;
            }
        }

        foreach ($items as &$entries) {
            usort($entries, fn ($a, $b) => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);

            foreach ($entries as &$entry) {
                unset($entry['order']);
            }
            unset($entry);
        }
        unset($entries);

        return $items;
    }

    /**
     * @param  array<int, mixed>  $entries
     * @return array<int, mixed>
     */
    private function legacyEntries(array $entries): array
    {
        return array_map(
            fn ($entry) => is_array($entry)
                ? ['location' => AdminMenuLocation::Extensions->value] + $entry
                : $entry,
            $entries,
        );
    }

    /**
     * @return array{location: string, label: string, url: string, children: array<int, array{label: string, url: string, badge?: int, badge_style?: string}>, order: int, sidebar?: true, icon?: string}|null
     */
    private function item(mixed $entry, string $addon): ?array
    {
        if (! is_array($entry)) {
            return null;
        }

        $location = $entry['location'] ?? null;
        if (! is_string($location) || AdminMenuLocation::tryFrom($location) === null) {
            return null;
        }

        $label = $entry['label'] ?? null;
        if (! is_string($label) || $label === '') {
            return null;
        }

        if (! $this->can($entry['permission'] ?? null)) {
            return null;
        }

        $url = $this->url($entry, $addon);
        if ($url === null) {
            return null;
        }

        $children = [];
        foreach ((array) ($entry['children'] ?? []) as $child) {
            if (! is_array($child)) {
                continue;
            }

            $childLabel = $child['label'] ?? null;
            if (! is_string($childLabel) || $childLabel === '' || ! $this->can($child['permission'] ?? null)) {
                continue;
            }

            $childUrl = $this->url($child, $addon);
            if ($childUrl !== null) {
                $children[] = ['label' => $childLabel, 'url' => $childUrl] + $this->badge($child);
            }
        }

        return [
            'location' => $location,
            'label' => $label,
            'url' => $url,
            'children' => $children,
            'order' => (int) ($entry['order'] ?? 100),
        ] + $this->sidebar($entry);
    }

    /**
     * The keys of an entry that asked for a sidebar section on its own pages,
     * and nothing for one that did not: an entry without the request keeps the
     * shape it always had.
     *
     * @param  array<string, mixed>  $entry
     * @return array{sidebar?: true, icon?: string}
     */
    private function sidebar(array $entry): array
    {
        if (($entry['sidebar'] ?? false) !== true) {
            return [];
        }

        $icon = $entry['icon'] ?? null;

        return [
            'sidebar' => true,
            'icon' => is_string($icon) && preg_match(self::ICON, $icon) === 1 ? $icon : self::DEFAULT_ICON,
        ];
    }

    /**
     * The count shown beside a child link. Only a whole number above zero is a
     * count; anything else leaves the link plain.
     *
     * @param  array<string, mixed>  $child
     * @return array{badge?: int, badge_style?: string}
     */
    private function badge(array $child): array
    {
        $count = $child['badge'] ?? null;
        if (! is_int($count) && ! (is_string($count) && ctype_digit($count))) {
            return [];
        }

        if ((int) $count < 1) {
            return [];
        }

        $style = $child['badge_style'] ?? null;

        return ['badge' => (int) $count]
            + (in_array($style, self::BADGE_STYLES, true) ? ['badge_style' => $style] : []);
    }

    private function can(?string $permission): bool
    {
        if ($permission === null || $permission === '') {
            return true;
        }

        return auth('admin')->user()?->role?->hasPermission($permission) ?? false;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function url(array $entry, string $addon): ?string
    {
        $route = $entry['route'] ?? null;

        if (is_string($route) && $route !== '') {
            try {
                if (! Route::has($route)) {
                    Log::warning("Addon {$addon}: menu route {$route} is not registered, the entry is skipped");

                    return null;
                }

                return route($route, (array) ($entry['parameters'] ?? []));
            } catch (Throwable $e) {
                Log::warning("Addon {$addon}: menu route {$route} cannot be built — ".$e->getMessage());

                return null;
            }
        }

        $url = $entry['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
