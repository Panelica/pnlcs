<?php

namespace Modules\Addons\ProductFeed\Services;

use App\Models\AddonSetting;
use App\Models\ConfigOption;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Services\AddonService;
use App\Services\ConfigOptionService;
use Illuminate\Support\Collection;

/**
 * The public catalogue: what the store shows to anyone, as data, so a website
 * can print the same prices and options the order form charges.
 *
 * Only what a visitor of the store can already see goes in: products that are
 * neither hidden nor retired, their option values and addons that are not
 * hidden, priced in the default currency, the one the store sells in.
 */
class ProductFeed
{
    public const ADDON = 'productfeed';

    public function __construct(
        private ConfigOptionService $configOptions,
        private AddonService $addons,
    ) {}

    /**
     * @return array{currency: array{code: string, prefix: string, suffix: string}|null, groups: list<array<string, mixed>>}
     */
    public function build(?string $groupSlug = null, ?string $productSlug = null, ?string $language = null): array
    {
        $currency = Currency::getDefault();

        $groups = $this->publishedGroups()
            ->when($groupSlug !== null, fn (Collection $groups) => $groups->where('slug', $groupSlug))
            ->map(fn (ProductGroup $group) => $this->group($group, $productSlug, $language))
            ->filter(fn (array $group) => $group['products'] !== [])
            ->values()
            ->all();

        return [
            'currency' => $currency ? ['code' => (string) $currency->code, 'prefix' => (string) $currency->prefix, 'suffix' => (string) $currency->suffix] : null,
            'groups' => $groups,
        ];
    }

    /**
     * The groups the operator publishes: those named in the settings, or every
     * group the store lists when none is named.
     *
     * @return Collection<int, ProductGroup>
     */
    public function publishedGroups(): Collection
    {
        $named = self::listSetting('groups');
        $query = ProductGroup::query()->orderBy('sort_order')->orderBy('id');

        return $named === []
            ? $query->where('hidden', false)->get()
            : $query->whereIn('slug', $named)->get();
    }

    /**
     * A comma or newline separated setting, as a list of trimmed values.
     *
     * @return list<string>
     */
    public static function listSetting(string $key): array
    {
        $raw = (string) AddonSetting::getSetting(self::ADDON, $key, '');

        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []), fn (string $value) => $value !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function group(ProductGroup $group, ?string $productSlug, ?string $language): array
    {
        $products = Product::query()
            ->with(['pricing', 'terms', 'translations'])
            ->active()
            ->where('group_id', $group->id)
            ->when($productSlug !== null, fn ($query) => $query->where('slug', $productSlug))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return [
            'name' => (string) $group->name,
            'slug' => (string) $group->slug,
            'headline' => (string) $group->headline,
            'tagline' => (string) $group->tagline,
            'products' => $products->map(fn (Product $product) => $this->product($product, $language))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function product(Product $product, ?string $language): array
    {
        $prices = [];
        foreach ($product->pricedCycles() as $cycle => $price) {
            $prices[$cycle] = ['price' => $price, 'setup_fee' => $product->setupFeeFor($cycle)];
        }
        $cycles = array_keys($prices);

        return [
            'name' => (string) $product->name,
            'slug' => (string) $product->slug,
            'pay_type' => (string) $product->pay_type,
            'description' => $product->localizedDescription(),
            'description_html' => $product->descriptionHtml(),
            'taxed' => (bool) $product->tax,
            'order_url' => route('client.store.configure', array_filter(['product' => $product->slug, 'lang' => $language])),
            'prices' => $prices,
            'priced_by_options' => $product->pricedByOptions(),
            'options' => $this->configOptions->groupsFor($product)
                ->flatMap(fn ($group) => $group->options)
                ->map(fn (ConfigOption $option) => $this->option($option, $cycles))
                ->values()
                ->all(),
            'addons' => $this->addons->availableFor($product)
                ->map(fn (ProductAddon $addon) => $this->addon($addon, $cycles))
                ->filter(fn (array $addon) => $addon['prices'] !== [])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  list<string>  $cycles
     * @return array<string, mixed>
     */
    private function option(ConfigOption $option, array $cycles): array
    {
        return [
            'name' => $option->displayName(),
            'type' => (string) $option->option_type,
            'choices' => $option->subs
                ->map(fn (ConfigOptionSub $sub) => [
                    'name' => $sub->displayName(),
                    'prices' => $this->pricesOf($cycles, fn (string $cycle) => $sub->offeredOn($cycle) ? $sub->priceFor($cycle) : null),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  list<string>  $cycles
     * @return array<string, mixed>
     */
    private function addon(ProductAddon $addon, array $cycles): array
    {
        return [
            'name' => (string) $addon->name,
            'description' => (string) $addon->description,
            'prices' => $this->pricesOf($cycles, fn (string $cycle) => $addon->offeredOn($cycle) ? $addon->priceFor($cycle) : null),
        ];
    }

    /**
     * The price on each of the product's cycles, leaving out the cycles where
     * the item is not sold.
     *
     * @param  list<string>  $cycles
     * @param  callable(string): ?float  $priceOn
     * @return array<string, float>
     */
    private function pricesOf(array $cycles, callable $priceOn): array
    {
        $prices = [];
        foreach ($cycles as $cycle) {
            $price = $priceOn($cycle);
            if ($price !== null) {
                $prices[$cycle] = $price;
            }
        }

        return $prices;
    }
}
