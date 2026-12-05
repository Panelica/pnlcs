<?php

use App\Models\AddonSetting;
use App\Models\Admin;
use App\Models\ConfigOption;
use App\Models\ConfigOptionGroup;
use App\Models\ConfigOptionLink;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\ProductTranslation;
use App\Models\Setting;
use App\Providers\AddonServiceProvider;
use App\Services\AddonManager;
use Illuminate\Support\Facades\Cache;

/*
 * The Product Feed addon: the public catalogue as JSON at /feed/products.json,
 * with the prices and options the order form charges.
 */

function bootProductFeedAddon(): void
{
    Setting::set('addon_productfeed_active', '1', 'addons');
    app()->forgetInstance(AddonManager::class);
    (new AddonServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
}

/** @param  array<string, float|int>  $prices */
function feedPrice(string $type, int $relId, array $prices): void
{
    $cycles = ['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'];
    Pricing::create($prices + ['type' => $type, 'rel_id' => $relId, 'currency_id' => Currency::getDefault()->id]
        + array_fill_keys($cycles, -1) + array_fill_keys(array_map(fn ($c) => $c.'_setup', $cycles), 0));
}

/** A group "Backup" with a plan sold monthly and yearly, one option and one addon. */
function feedCatalogue(): array
{
    Currency::query()->update(['is_default' => false]);
    Currency::factory()->default()->create(['code' => 'EUR', 'prefix' => '€', 'suffix' => '']);

    $group = ProductGroup::factory()->create(['name' => 'Backup', 'slug' => 'feed-backup', 'hidden' => false, 'headline' => 'Off-site copies']);
    $plan = Product::factory()->create(['group_id' => $group->id, 'name' => 'Backup 500', 'slug' => 'feed-backup-500', 'description' => 'Plain **500 GB**.', 'tax' => true]);
    feedPrice('product', $plan->id, ['monthly' => 24, 'annually' => 240, 'annually_setup' => 10]);

    $options = ConfigOptionGroup::create(['name' => 'Backup 500 extras']);
    ConfigOptionLink::create(['group_id' => $options->id, 'product_id' => $plan->id]);
    $space = ConfigOption::create(['group_id' => $options->id, 'option_name' => 'addon|Extra space', 'option_type' => 'dropdown', 'sort_order' => 1]);
    $none = ConfigOptionSub::create(['config_id' => $space->id, 'option_name' => 'none|None', 'sort_order' => 0]);
    $hundred = ConfigOptionSub::create(['config_id' => $space->id, 'option_name' => 'Space +100 GB|+100 GB', 'sort_order' => 1]);
    $yearOnly = ConfigOptionSub::create(['config_id' => $space->id, 'option_name' => 'Space +300 GB|+300 GB', 'sort_order' => 2]);
    ConfigOptionSub::create(['config_id' => $space->id, 'option_name' => 'Secret|Not for sale', 'sort_order' => 3, 'hidden' => true]);
    feedPrice(ConfigOptionSub::PRICING_TYPE, $none->id, ['monthly' => 0, 'annually' => 0]);
    feedPrice(ConfigOptionSub::PRICING_TYPE, $hundred->id, ['monthly' => 3, 'annually' => 30]);
    feedPrice(ConfigOptionSub::PRICING_TYPE, $yearOnly->id, ['annually' => 60]);

    $addon = ProductAddon::create(['name' => 'Priority support', 'description' => 'Answer within 4 hours.', 'packages' => (string) $plan->id, 'hidden' => false, 'retired' => false, 'sort_order' => 1]);
    feedPrice('addon', $addon->id, ['annually' => 50]);

    return compact('group', 'plan');
}

it('is not served while the addon is inactive', function () {
    $this->getJson('/feed/products.json')->assertNotFound();
});

it('shows the admin the feed address of every published group', function () {
    feedCatalogue();
    bootProductFeedAddon();

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route('admin.config.addons.modules.show', 'productfeed'))
        ->assertOk()
        ->assertSee(url('feed/products.json').'?group=feed-backup')
        ->assertSee('Groups to publish');
});

it('publishes the visible products with their prices, options and addons', function () {
    ['group' => $group] = feedCatalogue();
    Product::factory()->create(['group_id' => $group->id, 'slug' => 'feed-hidden', 'hidden' => true]);
    Product::factory()->create(['group_id' => $group->id, 'slug' => 'feed-retired', 'retired' => true]);
    $hiddenGroup = ProductGroup::factory()->create(['slug' => 'feed-internal', 'hidden' => true]);
    Product::factory()->create(['group_id' => $hiddenGroup->id, 'slug' => 'feed-internal-plan']);
    bootProductFeedAddon();

    $response = $this->getJson('/feed/products.json?group=feed-backup')->assertOk();

    expect($response->json('currency'))->toBe(['code' => 'EUR', 'prefix' => '€', 'suffix' => ''])
        ->and($response->json('groups'))->toHaveCount(1)
        ->and($response->json('groups.0.headline'))->toBe('Off-site copies')
        ->and(array_column($response->json('groups.0.products'), 'slug'))->toBe(['feed-backup-500']);

    $plan = $response->json('groups.0.products.0');
    expect($plan['prices'])->toEqual(['monthly' => ['price' => 24, 'setup_fee' => 0], 'annually' => ['price' => 240, 'setup_fee' => 10]])
        ->and($plan['taxed'])->toBeTrue()
        ->and($plan['description_html'])->toContain('<strong>500 GB</strong>')
        ->and($plan['order_url'])->toBe(route('client.store.configure', ['product' => 'feed-backup-500']))
        ->and($plan['options'][0]['name'])->toBe('Extra space')
        ->and($plan['options'][0]['choices'])->toEqual([
            ['name' => 'None', 'prices' => ['monthly' => 0, 'annually' => 0]],
            ['name' => '+100 GB', 'prices' => ['monthly' => 3, 'annually' => 30]],
            ['name' => '+300 GB', 'prices' => ['annually' => 60]],
        ])
        ->and($plan['addons'])->toEqual([['name' => 'Priority support', 'description' => 'Answer within 4 hours.', 'prices' => ['annually' => 50]]]);

    expect($this->getJson('/feed/products.json?group=feed-internal')->json('groups'))->toBe([]);
});

it('publishes only the groups named in the settings, hidden ones included', function () {
    feedCatalogue();
    $landing = ProductGroup::factory()->create(['slug' => 'feed-landing', 'hidden' => true]);
    $product = Product::factory()->create(['group_id' => $landing->id, 'slug' => 'feed-landing-plan']);
    feedPrice('product', $product->id, ['annually' => 99]);
    AddonSetting::setSetting('productfeed', 'groups', 'feed-landing');
    bootProductFeedAddon();

    $groups = $this->getJson('/feed/products.json')->assertOk()->json('groups');

    expect(array_column($groups, 'slug'))->toBe(['feed-landing']);
});

it('narrows the feed to one product', function () {
    ['group' => $group] = feedCatalogue();
    Product::factory()->create(['group_id' => $group->id, 'slug' => 'feed-backup-1t']);
    bootProductFeedAddon();

    $products = $this->getJson('/feed/products.json?product=feed-backup-500')->json('groups.0.products');

    expect(array_column($products, 'slug'))->toBe(['feed-backup-500']);
});

it('gives the description and the order link in the language asked for', function () {
    ['plan' => $plan] = feedCatalogue();
    ProductTranslation::create(['product_id' => $plan->id, 'language' => 'it', 'description' => 'Semplice, 500 GB.']);
    bootProductFeedAddon();

    $product = $this->getJson('/feed/products.json?group=feed-backup&lang=it')->json('groups.0.products.0');

    expect($product['description'])->toBe('Semplice, 500 GB.')
        ->and($product['order_url'])->toBe(route('client.store.configure', ['product' => 'feed-backup-500', 'lang' => 'it']))
        ->and(app()->getLocale())->not->toBe('it');
});

it('ignores a language the panel does not have', function () {
    feedCatalogue();
    bootProductFeedAddon();

    $product = $this->getJson('/feed/products.json?group=feed-backup&lang=xx')->assertOk()->json('groups.0.products.0');

    expect($product['description'])->toBe('Plain **500 GB**.')
        ->and($product['order_url'])->toBe(route('client.store.configure', ['product' => 'feed-backup-500']));
});

it('refuses a malformed language code', function () {
    bootProductFeedAddon();

    $this->getJson('/feed/products.json?lang=../../etc')->assertUnprocessable()->assertJsonValidationErrors('lang');
});

// A caller that does not ask for JSON (a server fetching the feed, a browser
// script on another domain) got a redirect to the home page for a bad query.
it('answers a bad query with JSON even to a caller that did not ask for it, and reads the language in lower case', function () {
    feedCatalogue();
    AddonSetting::setSetting('productfeed', 'allowed_origins', 'https://www.example.com');
    bootProductFeedAddon();

    $this->get('/feed/products.json?lang=../../etc', ['Origin' => 'https://www.example.com'])
        ->assertUnprocessable()->assertJsonValidationErrors('lang')
        ->assertHeader('Access-Control-Allow-Origin', 'https://www.example.com');

    $this->get('/feed/products.json?lang=EN')->assertOk()->assertJsonStructure(['groups']);
});

it('lets only the configured websites read it from a browser', function () {
    feedCatalogue();
    AddonSetting::setSetting('productfeed', 'allowed_origins', "https://www.example.com\nhttps://shop.example.org");
    bootProductFeedAddon();

    $this->getJson('/feed/products.json', ['Origin' => 'https://www.example.com'])
        ->assertHeader('Access-Control-Allow-Origin', 'https://www.example.com');
    $this->getJson('/feed/products.json', ['Origin' => 'https://evil.example.net'])
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('keeps an answer for the cache minutes, so a price change shows afterwards', function () {
    ['plan' => $plan] = feedCatalogue();
    Cache::flush();
    AddonSetting::setSetting('productfeed', 'cache_minutes', '5');
    bootProductFeedAddon();

    $this->getJson('/feed/products.json?group=feed-backup')->assertHeader('Cache-Control', 'max-age=300, public');
    Pricing::where('type', 'product')->where('rel_id', $plan->id)->update(['annually' => 260]);

    expect($this->getJson('/feed/products.json?group=feed-backup')->json('groups.0.products.0.prices.annually.price'))->toEqual(240);

    $this->travel(6)->minutes();
    expect($this->getJson('/feed/products.json?group=feed-backup')->json('groups.0.products.0.prices.annually.price'))->toEqual(260);
});
