<?php

namespace Modules\Addons\ProductFeed;

use App\Contracts\AddonModuleInterface;
use Illuminate\Http\Request;
use Modules\Addons\ProductFeed\Services\ProductFeed;

/**
 * Publishes the store's catalogue as JSON at /feed/products.json, so a
 * website can show the prices and options the order form charges without
 * copying them by hand.
 */
class ProductFeedModule implements AddonModuleInterface
{
    public function getName(): string
    {
        return ProductFeed::ADDON;
    }

    public function getDisplayName(): string
    {
        return 'Product Feed';
    }

    public function getDescription(): string
    {
        return 'Public JSON feed of the store catalogue (products, prices, options and addons) for your website.';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getAuthor(): string
    {
        return 'PNLCS';
    }

    /** @return array{success: bool, message: string} */
    public function activate(): array
    {
        return ['success' => true, 'message' => 'Product Feed activated'];
    }

    /** @return array{success: bool, message: string} */
    public function deactivate(): array
    {
        return ['success' => true, 'message' => 'Product Feed deactivated'];
    }

    /** @return list<array{name: string, label: string, type: string, default: string, hint: string}> */
    public function config(): array
    {
        return [
            ['name' => 'groups', 'label' => __('product-feed::addon.groups'), 'type' => 'text', 'default' => '',
                'hint' => __('product-feed::addon.groups_hint')],
            ['name' => 'allowed_origins', 'label' => __('product-feed::addon.allowed_origins'), 'type' => 'textarea', 'default' => '',
                'hint' => __('product-feed::addon.allowed_origins_hint')],
            ['name' => 'cache_minutes', 'label' => __('product-feed::addon.cache_minutes'), 'type' => 'text', 'default' => '10',
                'hint' => __('product-feed::addon.cache_minutes_hint')],
        ];
    }

    /** @return list<array{label: string, icon: string, url: string}> */
    public function sidebar(): array
    {
        return [];
    }

    /** @return array{success: bool, message: string} */
    public function upgrade(string $fromVersion): array
    {
        return ['success' => true, 'message' => 'Upgraded from '.e($fromVersion)];
    }

    public function output(Request $request): string
    {
        $url = url('feed/products.json');
        $groups = app(ProductFeed::class)->publishedGroups();

        $html = '<p>'.e(__('product-feed::addon.intro')).'</p>';
        $html .= '<p><a href="'.e($url).'" target="_blank" rel="noopener"><code>'.e($url).'</code></a></p>';
        $html .= '<p style="font-size:13px;color:var(--pn-muted);">'.e(__('product-feed::addon.parameters')).'</p>';
        $html .= '<h6 style="margin-top:16px;">'.e(__('product-feed::addon.published_groups')).'</h6>';

        if ($groups->isEmpty()) {
            return $html.'<p style="color:var(--pn-muted);">'.e(__('product-feed::addon.no_groups')).'</p>';
        }

        $html .= '<ul>';
        foreach ($groups as $group) {
            $groupUrl = $url.'?group='.rawurlencode((string) $group->slug);
            $html .= '<li>'.e((string) $group->name).' — <a href="'.e($groupUrl).'" target="_blank" rel="noopener"><code>'.e($groupUrl).'</code></a></li>';
        }

        return $html.'</ul>';
    }
}
