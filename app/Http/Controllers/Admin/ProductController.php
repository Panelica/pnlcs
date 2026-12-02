<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\InvoiceItemGroup;
use App\Models\InvoiceProduct;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\Service;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Contracts\ModuleProductPanelInterface;
use App\Services\Module\ModuleConfigService;
use App\Services\Module\ModuleRegistry;
use App\Support\ContentTranslations;
use App\Support\UniqueSlug;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function index()
    {
        $groups = ProductGroup::with('products')->orderBy('sort_order')->get();

        return view('admin.products.index', compact('groups'));
    }

    /**
     * Invoice items are separate from sellable products: they are ready-made
     * lines for invoices written by hand. They get their own page, groups and
     * pagination so the product catalogue stays about products.
     */
    public function invoiceItems(Request $request)
    {
        $validated = $request->validate([
            'sort' => ['nullable', Rule::in(['name', 'group', 'price'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
            'group' => ['nullable', 'integer', 'exists:invoice_item_groups,id'],
            'subgroup' => ['nullable', 'integer', 'exists:invoice_item_groups,id'],
        ]);

        $sort = $validated['sort'] ?? 'group';
        $direction = $validated['direction'] ?? 'asc';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = InvoiceProduct::query()
            ->select('invoice_products.*')
            ->with(['group.parent']);

        if (! empty($validated['group'])) {
            $groupId = (int) $validated['group'];
            $query->whereHas('group', fn ($groupQuery) => $groupQuery
                ->where('id', $groupId)
                ->orWhere('parent_id', $groupId));
        }

        if (! empty($validated['subgroup'])) {
            $query->where('invoice_item_group_id', (int) $validated['subgroup']);
        }

        if ($sort === 'group') {
            $query->leftJoin('invoice_item_groups as item_groups', 'item_groups.id', '=', 'invoice_products.invoice_item_group_id')
                ->leftJoin('invoice_item_groups as parent_groups', 'parent_groups.id', '=', 'item_groups.parent_id')
                ->orderByRaw('CASE WHEN item_groups.id IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw('COALESCE(parent_groups.name, item_groups.name) '.$direction)
                ->orderByRaw('CASE WHEN item_groups.parent_id IS NULL THEN 0 ELSE 1 END')
                ->orderBy('item_groups.name', $direction)
                ->orderBy('invoice_products.name');
        } elseif ($sort === 'price') {
            $query->orderBy('invoice_products.price', $direction)
                ->orderBy('invoice_products.name');
        } else {
            $query->orderBy('invoice_products.name', $direction);
        }

        $invoiceProducts = $query->paginate($perPage)->withQueryString();

        $groups = InvoiceItemGroup::whereNull('parent_id')
            ->with(['children' => fn ($children) => $children->withCount('items')])
            ->withCount('items')
            ->orderBy('name')
            ->get();

        $taxRateOptions = $this->taxRateOptions();
        $defaultTaxLabel = $taxRateOptions->first()?->name ?? '';

        return view('admin.products.invoice-items', compact(
            'invoiceProducts',
            'groups',
            'taxRateOptions',
            'defaultTaxLabel',
            'sort',
            'direction',
            'perPage'
        ));
    }

    /**
     * The rates offered when pricing a catalog product, narrowed to the
     * company's own country.
     *
     * @return \Illuminate\Support\Collection<int, TaxRule>
     */
    private function taxRateOptions()
    {
        $country = (string) Setting::get('Country', '');

        $options = TaxRule::where('country', $country)
            ->where('state', '')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        if ($options->isEmpty()) {
            $options = TaxRule::orderBy('name')->get();
        }

        return $options->unique('name')->values();
    }

    public function createGroup()
    {
        return view('admin.products.create-group');
    }

    public function storeGroup(Request $request)
    {
        $validated = $request->validate(['name' => 'required|string|max:255', 'headline' => 'nullable|string', 'tagline' => 'nullable|string']);
        $validated['slug'] = UniqueSlug::for(ProductGroup::class, $validated['name'], 'group');
        ProductGroup::create($validated);

        return redirect()->route('admin.products.index')->with('success', __('admin.messages.product_group_created'));
    }

    /**
     * A group could be created and never touched again: no rename, no way to
     * take it off the store, no delete (#246). The same form as creating it,
     * with Hidden.
     */
    public function editGroup(ProductGroup $group)
    {
        return view('admin.products.create-group', ['group' => $group]);
    }

    public function updateGroup(Request $request, ProductGroup $group)
    {
        $validated = $request->validate(['name' => 'required|string|max:255', 'headline' => 'nullable|string', 'tagline' => 'nullable|string']);
        // The slug stays: a rename does not move the group's address.
        $validated['hidden'] = $request->boolean('hidden');
        $group->update($validated);

        return redirect()->route('admin.products.index')->with('success', __('admin.messages.product_group_updated'));
    }

    /**
     * products.group_id cascades on delete in the database, so deleting a
     * group would take its products with it, deleted ones included, and the
     * services that name them would be left naming nothing. A group is
     * deleted only when it holds no product; deleted products are cleared
     * with it only when no service names them.
     */
    public function destroyGroup(ProductGroup $group)
    {
        $live = $group->products()->count();
        if ($live > 0) {
            return back()->with('error', __('admin.messages.product_group_not_empty', ['count' => $live]));
        }

        $deleted = Product::onlyTrashed()->where('group_id', $group->id)->get();
        if ($deleted->isNotEmpty() && Service::whereIn('product_id', $deleted->modelKeys())->exists()) {
            return back()->with('error', __('admin.messages.product_group_has_history'));
        }

        DB::transaction(function () use ($group, $deleted) {
            $deleted->each->forceDelete();
            $group->delete();
        });

        return redirect()->route('admin.products.index')->with('success', __('admin.messages.product_group_deleted'));
    }

    /**
     * The plans a module's server offers, for the product form.
     *
     * Asked of the first active server of that type - the plans are the
     * panel's, not ours. Anything that goes wrong answers with an empty list
     * and a reason, so the form can say why instead of showing an empty box.
     *
     * @return array{packages: array<int, array{id: string, name: string}>, error: ?string}
     */
    /**
     * @return array<string, mixed>
     */
    private function productConfig(Product $product): array
    {
        $config = is_string($product->config_options)
            ? json_decode($product->config_options, true)
            : ($product->config_options ?? []);

        return is_array($config) ? $config : [];
    }

    private function packagesFor(?string $moduleType): array
    {
        $moduleType = trim((string) $moduleType);

        if ($moduleType === '') {
            return ['packages' => [], 'error' => null];
        }

        $registry = app(ModuleRegistry::class);
        $module = $registry->getServerModule($moduleType);

        // A module without server records (needsServerRecord(): false) lists
        // its plans from its own account; it says why when it cannot.
        $server = $registry->usesServerRecords($moduleType)
            ? Server::where('type', $moduleType)->where('active', true)->first()
            : null;

        if (! $server && $registry->usesServerRecords($moduleType)) {
            return ['packages' => [], 'error' => __('admin.products.no_server_for_module')];
        }

        if (! $module || ! method_exists($module, 'listPackages')) {
            return ['packages' => [], 'error' => __('admin.products.module_lists_no_packages')];
        }

        try {
            $packages = $module->listPackages($server);
        } catch (\Throwable $e) {
            // Without a server there is no server to blame: the module's own words.
            return ['packages' => [], 'error' => $server
                ? __('admin.products.package_list_failed', ['error' => $e->getMessage()])
                : $e->getMessage()];
        }

        if ($packages === []) {
            return ['packages' => [], 'error' => $server
                ? __('admin.products.package_list_empty', ['host' => $server->hostname ?: $server->ip_address])
                : __('admin.products.module_lists_no_packages')];
        }

        return ['packages' => $packages, 'error' => null];
    }

    /**
     * Live lookup for the form when the module is changed.
     */
    public function packages(Request $request)
    {
        return response()->json($this->packagesFor($request->query('module')));
    }

    /**
     * Panels the product form should render: one per server module that owns
     * its own product card. Each panel hides itself until its module is
     * selected, so switching the module still shows the right one.
     *
     * @return array<string, \Illuminate\Contracts\Support\Htmlable>
     */
    private function moduleProductPanels(Product $product): array
    {
        $panels = [];
        $registry = app(ModuleRegistry::class);

        foreach (array_keys($registry->serverModuleNames()) as $type) {
            $module = $this->productPanelModule((string) $type);
            if (! $module instanceof ModuleProductPanelInterface) {
                continue;
            }
            $panel = $module->productPanel($product);
            if ($panel !== null) {
                $panels[(string) $type] = $panel;
            }
        }

        return $panels;
    }

    private function productPanelModule(string $type): ?object
    {
        $type = strtolower(trim($type));
        if ($type === '') {
            return null;
        }

        try {
            return app(ModuleRegistry::class)->getServerModule($type);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, ModuleProductPanelInterface>
     */
    private function productPanelModulesFor(string $type): array
    {
        $type = strtolower(trim($type));
        $modules = [];

        foreach (array_keys(app(ModuleRegistry::class)->serverModuleNames()) as $name) {
            $module = $this->productPanelModule((string) $name);
            if (! $module instanceof ModuleProductPanelInterface) {
                continue;
            }
            if ($module->productPanelAppliesTo($type)) {
                $modules[(string) $name] = $module;
            }
        }

        return $modules;
    }

    /**
     * Nodes, storages, bridges and templates of a Proxmox server, for the
     * product form's drop-downs. Asked live, so the form offers what the
     * cluster really has rather than names typed from memory.
     */
    public function proxmoxCatalog(Request $request)
    {
        $server = Server::where('type', 'proxmox')
            ->when($request->integer('server_id'), fn ($q, $id) => $q->whereKey($id))
            ->orderByDesc('active')->first();

        if (! $server) {
            return response()->json(['ok' => false, 'error' => __('admin.products.no_server_for_module')]);
        }

        $module = app(ModuleRegistry::class)->getServerModule('proxmox');
        try {
            $catalog = $module->catalog($server, (string) $request->query('node', ''));
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()]);
        }

        return response()->json($catalog + ['server_id' => $server->id]);
    }

    /**
     * Build the order options (operating system, memory, cores, disk) of a
     * Proxmox product from the short form on its page, in one step.
     */
    public function proxmoxOptions(Request $request, Product $product)
    {
        if (strtolower((string) $product->server_type) !== 'proxmox') {
            return response()->json(['success' => false, 'message' => __('proxmox.product.opt_save_first')], 422);
        }

        $request->validate([
            'options' => 'required|array',
            'options.*.title' => 'nullable|string|max:80',
            'options.*.choices' => 'required|array|min:1|max:30',
            'options.*.choices.*.value' => 'required|string|max:255',
            'options.*.choices.*.label' => 'nullable|string|max:80',
            'options.*.choices.*.price' => 'nullable|numeric|min:0|max:100000',
        ]);

        $group = \Modules\Servers\Proxmox\ProxmoxOrderOptions::create($product, (array) $request->input('options'));
        \App\Models\ActivityLog::log("Order options created for Proxmox product #{$product->id} (group #{$group->id})", auth('admin')->user()?->full_name ?: 'admin');

        return response()->json([
            'success' => true,
            'message' => __('proxmox.product.opt_created'),
            'linked' => \Modules\Servers\Proxmox\ProxmoxOrderOptions::linked($product->fresh()),
        ]);
    }

    /**
     * The Proxmox part of the product form, validated and ready to merge into
     * config_options.
     */
    private function proxmoxConfig(Request $request): array
    {
        $v = $request->validate([
            'pve_type' => 'required|in:qemu,lxc',
            'pve_node' => ['nullable', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'pve_template' => 'nullable|integer|min:100',
            'pve_ostemplate' => 'nullable|string|max:255',
            'pve_iso' => 'nullable|string|max:255',
            'pve_storage' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'pve_bridge' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'pve_vlan' => 'nullable|integer|min:0|max:4094',
            'pve_rate' => 'nullable|numeric|min:0|max:100000',
            'pve_cores' => 'required|integer|min:1|max:512',
            'pve_sockets' => 'nullable|integer|min:1|max:8',
            'pve_cpulimit' => 'nullable|numeric|min:0|max:512',
            'pve_memory' => 'required|integer|min:64',
            'pve_swap' => 'nullable|integer|min:0',
            'pve_disk' => 'required|integer|min:1',
            'pve_bandwidth' => 'nullable|integer|min:0',
            'pve_snapshots' => 'nullable|integer|min:0|max:50',
            'pve_backups' => 'nullable|integer|min:0|max:100',
            'pve_ipv4' => 'required|in:dhcp,pool',
            'pve_ipv6' => 'nullable|in:none,auto',
            'pve_ciuser' => ['nullable', 'regex:/^[a-z_][a-z0-9_-]{0,31}$/'],
            'pve_nameserver' => 'nullable|string|max:255',
            'pve_os_choices' => 'nullable|array',
            'pve_os_choices.*' => 'string|max:255',
        ]);

        if ($v['pve_type'] === 'lxc' && blank($v['pve_ostemplate'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['pve_ostemplate' => __('proxmox.error.no_ostemplate')]);
        }
        if ($v['pve_type'] === 'qemu' && blank($v['pve_template'] ?? null) && blank($v['pve_iso'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['pve_template' => __('proxmox.error.no_template')]);
        }

        $names = (array) $request->input('pve_os_names', []);

        return [
            'pve_type' => $v['pve_type'],
            'pve_node' => (string) ($v['pve_node'] ?? ''),
            'pve_template' => (string) ($v['pve_template'] ?? ''),
            'pve_ostemplate' => (string) ($v['pve_ostemplate'] ?? ''),
            'pve_iso' => (string) ($v['pve_iso'] ?? ''),
            'pve_storage' => $v['pve_storage'],
            'pve_bridge' => $v['pve_bridge'],
            'pve_vlan' => (int) ($v['pve_vlan'] ?? 0),
            'pve_rate' => (float) ($v['pve_rate'] ?? 0),
            'pve_firewall' => $request->boolean('pve_firewall') ? 1 : 0,
            'pve_cores' => (int) $v['pve_cores'],
            'pve_sockets' => (int) ($v['pve_sockets'] ?? 1),
            'pve_cpulimit' => (float) ($v['pve_cpulimit'] ?? 0),
            'pve_memory' => (int) $v['pve_memory'],
            'pve_swap' => (int) ($v['pve_swap'] ?? 512),
            'pve_disk' => (int) $v['pve_disk'],
            'pve_bandwidth' => (int) ($v['pve_bandwidth'] ?? 0),
            'pve_snapshots' => (int) ($v['pve_snapshots'] ?? 0),
            'pve_backups' => (int) ($v['pve_backups'] ?? 0),
            'pve_ipv4' => $v['pve_ipv4'],
            'pve_ipv6' => $v['pve_ipv6'] ?? 'none',
            'pve_nesting' => $request->boolean('pve_nesting') ? 1 : 0,
            'pve_protection' => $request->boolean('pve_protection') ? 1 : 0,
            'pve_ciuser' => (string) ($v['pve_ciuser'] ?? 'root') ?: 'root',
            'pve_ciupgrade' => $request->boolean('pve_ciupgrade') ? 1 : 0,
            'pve_nameserver' => (string) ($v['pve_nameserver'] ?? ''),
            'pve_os_choices' => collect($v['pve_os_choices'] ?? [])
                ->map(fn ($id) => ['id' => (string) $id, 'name' => trim((string) ($names[$id] ?? '')) ?: \Modules\Servers\Proxmox\ProxmoxPlan::imageName((string) $id)])
                ->values()->all(),
        ];
    }

    public function create()
    {
        $groups = ProductGroup::orderBy('sort_order')->get();
        $currencies = Currency::all();

        return view('admin.products.create', [
            'groups' => $groups,
            'currencies' => $currencies,
            // Without these the form could not say how the product is set up,
            // and a product with no module is sold and never provisioned.
            'serverModules' => app(ModuleRegistry::class)->serverModuleNames(),
            'sslModules' => app(ModuleRegistry::class)->sslModuleNames(),
            'serverGroups' => ServerGroup::orderBy('name')->get(),
            'packageList' => ['packages' => [], 'error' => null],
            'translationLanguages' => ContentTranslations::languages(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate(\App\Services\ProductCreator::rules());

        $moduleType = ($validated['type'] ?? '') === 'ssl'
            ? ''
            : strtolower((string) ($validated['server_type'] ?? ''));
        $moduleConfig = app(ModuleConfigService::class);
        $moduleErrors = $moduleConfig->validateProduct($moduleType, $request->all());
        if ($moduleErrors !== []) {
            return back()->withInput()->withErrors($moduleErrors);
        }

        $product = app(\App\Services\ProductCreator::class)->create(
            $validated,
            (array) $request->input('pricing', []),
            $request->filled('package_name') ? (string) $request->input('package_name') : null,
        );

        $moduleConfig->saveProductConfig($product, $moduleType, $request->all());

        ContentTranslations::save($product->translations(), (array) $request->input('translations', []), ['description']);

        return redirect()->route('admin.products.edit', $product)->with('success', __('admin.messages.product_created'));
    }

    public function edit(Product $product)
    {
        $product->loadMissing('translations');
        $groups = ProductGroup::orderBy('sort_order')->get();
        $currencies = Currency::all();
        $pricing = Pricing::where('type', 'product')->where('rel_id', $product->id)->get()->keyBy('currency_id');

        // Best-effort: load panel plans for the Panelica plan dropdown, and the
        // app catalogue for the App Hosting dropdown. Both fall back to a plain
        // text field in the view when the panel cannot be reached.
        $panelicaPlans = [];
        $panelicaTemplates = [];
        $server = Server::where('type', 'panelica')->where('active', true)->first();
        if ($server) {
            $module = null;
            try {
                $module = app(ModuleRegistry::class)->getServerModule('panelica');
            } catch (\Throwable $e) {
                $module = null;
            }
            if ($module && method_exists($module, 'listPlans')) {
                try {
                    $panelicaPlans = $module->listPlans($server);
                } catch (\Throwable $e) {
                    $panelicaPlans = [];
                }
            }
            if ($module && method_exists($module, 'appTemplates')) {
                try {
                    $panelicaTemplates = $module->appTemplates($server);
                } catch (\Throwable $e) {
                    $panelicaTemplates = [];
                }
            }
        }


        return view('admin.products.edit', [
            'product' => $product,
            'groups' => $groups,
            'currencies' => $currencies,
            'pricing' => $pricing,
            'panelicaPlans' => $panelicaPlans,
            'panelicaTemplates' => $panelicaTemplates,
            'serverModules' => app(ModuleRegistry::class)->serverModuleNames(),
            'sslModules' => app(ModuleRegistry::class)->sslModuleNames(),
            'serverGroups' => ServerGroup::orderBy('name')->get(),
            'packageList' => $this->packagesFor($product->server_type),
            // Upgrade packages: only products the same module provisions,
            // the only moves UpgradeService::canMoveTo() allows anyway.
            'upgradeCandidates' => Product::where('id', '!=', $product->id)
                ->whereRaw('LOWER(COALESCE(server_type, \'\')) = ?', [strtolower((string) $product->server_type)])
                ->with('group:id,name')
                ->orderBy('group_id')->orderBy('name')->get(['id', 'name', 'group_id', 'hidden', 'retired']),
            'selectedUpgrades' => $product->upgradeProducts()->pluck('products.id')->map(fn ($id) => (int) $id)->all(),
            'proxmoxServers' => Server::where('type', 'proxmox')->orderByDesc('active')->orderBy('name')->get(['id', 'name', 'active']),
            'pveOrderOptions' => strtolower((string) $product->server_type) === 'proxmox' ? \Modules\Servers\Proxmox\ProxmoxOrderOptions::linked($product) : [],
            'moduleProductPanels' => $this->moduleProductPanels($product),
            'selectedPackage' => (string) ($this->productConfig($product)['package_name']
                ?? $this->productConfig($product)['panelica_plan_id']
                ?? $this->productConfig($product)['cpanel_package']
                ?? ''),
            'translationLanguages' => ContentTranslations::languages(),
        ]);
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'group_id' => 'required|exists:product_groups,id',
            'type' => 'required|in:hosting,reseller,vps,ssl,other',
            'description' => 'nullable|string',
            'pay_type' => 'required|in:free,onetime,recurring',
            'hidden' => 'nullable|boolean',
            'retired' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'auto_setup' => 'nullable|in:order,payment,manual',
            // Empty: the general Automation settings apply.
            'suspend_after_days' => 'nullable|integer|min:0|max:365',
            'terminate_after_days' => 'nullable|integer|min:1|max:3650',
            // Only a module this installation actually has: it used to be free
            // text, so a typo left the product unprovisionable and silent.
            'server_type' => ['nullable', Rule::in(array_keys(app(ModuleRegistry::class)->serverModuleNames()))],
            'server_group_id' => 'nullable|exists:server_groups,id',
            'welcome_email_template' => 'nullable|string',
            'ssl_module' => 'nullable|string|max:100',
            'stock_control' => 'nullable|boolean',
            'stock_qty' => 'nullable|integer|min:0',
            'pricing' => 'nullable|array',
            'pricing.*' => 'nullable|array',
            'pricing.*.*' => 'nullable|numeric|min:-1',
            'upgrade_paths' => 'nullable|array',
            'upgrade_paths.*' => 'integer|exists:products,id',
            'free_domain_tlds' => 'nullable|string|max:500',
            'free_domain_cycles' => 'nullable|array',
            'free_domain_cycles.*' => 'in:monthly,quarterly,semiannually,annually,biennially,triennially',
            'translations' => 'nullable|array',
            'translations.*.description' => 'nullable|string',
        ]);
        unset($validated['pricing'], $validated['upgrade_paths'], $validated['translations']);

        // An SSL certificate is issued by its SSL module, not provisioned by a
        // server module. The form hides the module select for it, so whatever
        // value that hidden select still carries must not be kept.
        if (($validated['type'] ?? '') === 'ssl') {
            $validated['server_type'] = null;
        }

        $moduleType = ($validated['type'] ?? '') === 'ssl'
            ? ''
            : strtolower((string) ($validated['server_type'] ?? $product->server_type));
        $moduleConfig = app(ModuleConfigService::class);
        $moduleErrors = $moduleConfig->validateProduct($moduleType, $request->all(), $product);
        if ($moduleErrors !== []) {
            return back()->withInput()->withErrors($moduleErrors);
        }

        // The domain card: whether the order form offers a domain at all, and
        // a free first year for some extensions on some billing cycles.
        if ($request->boolean('domain_section')) {
            $validated['show_domain_options'] = $request->boolean('show_domain_options');
            $validated['free_domain'] = $request->boolean('free_domain');
            $validated['free_domain_tlds'] = collect(preg_split('/[\s,]+/', strtolower((string) ($validated['free_domain_tlds'] ?? ''))))
                ->filter()->map(fn ($tld) => '.'.ltrim($tld, '.'))->unique()->implode(',') ?: null;
            $validated['free_domain_cycles'] = implode(',', (array) ($validated['free_domain_cycles'] ?? [])) ?: null;
        } else {
            unset($validated['free_domain_tlds'], $validated['free_domain_cycles']);
        }

        // Checked before anything is saved, so a bad Proxmox field does not
        // leave the product half updated.
        $proxmoxConfig = $request->boolean('pve_section') && strtolower((string) ($validated['server_type'] ?? '')) === 'proxmox'
            ? $this->proxmoxConfig($request)
            : null;

        $panelType = ($validated['type'] ?? '') === 'ssl'
            ? 'ssl'
            : strtolower((string) ($validated['server_type'] ?? $product->server_type));
        foreach ($this->productPanelModulesFor($panelType) as $panelModule) {
            $panelErrors = $panelModule->validateProductPanel($request->all(), $product);
            if ($panelErrors !== []) {
                return back()->withInput()->withErrors($panelErrors);
            }
        }

        $validated['stock_control'] = $request->boolean('stock_control');
        $validated['stock_qty'] = (int) $request->input('stock_qty', 0);
        $validated['hidden'] = $request->boolean('hidden');
        $validated['retired'] = $request->boolean('retired');
        $validated['is_featured'] = $request->boolean('is_featured');
        $product->update($validated);

        ContentTranslations::save($product->translations(), (array) $request->input('translations', []), ['description']);

        // Upgrade packages, when the form carried the field. Only products of
        // the product's (possibly just changed) module are kept: a path to
        // another module could never be taken.
        if ($request->boolean('upgrade_paths_section')) {
            // Whether customers may move at all (the form carries a hidden 0
            // before the box); the list below is kept either way, for when
            // moving is allowed again.
            if ($request->has('allow_upgrades')) {
                $product->update(['allow_upgrades' => $request->boolean('allow_upgrades')]);
            }

            $module = strtolower((string) $product->fresh()->server_type);
            $ids = Product::whereIn('id', (array) $request->input('upgrade_paths', []))
                ->where('id', '!=', $product->id)
                ->get(['id', 'server_type'])
                ->filter(fn (Product $p) => strtolower((string) $p->server_type) === $module)
                ->pluck('id')->all();
            $product->upgradeProducts()->sync($ids);
        }

        // The plan the product sells, in the one key every module reads.
        if ($request->has('package_name')) {
            $config = $this->productConfig($product->fresh());
            $package = trim((string) $request->input('package_name'));
            // No package picked: leave the key out, as a new product does, so
            // the module's own default and older keys still apply.
            if ($package === '') {
                unset($config['package_name']);
            } else {
                $config['package_name'] = $package;
            }
            $product->update(['config_options' => $config]);
        }

        if ($proxmoxConfig !== null) {
            $product->update(['config_options' => array_merge($this->productConfig($product->fresh()), $proxmoxConfig)]);
        }

        // Panelica managed resources -> merged into config_options (preserves
        // feature text f1..f7 and any other existing keys). res_* are the
        // Panelica panel's limits, so only a Panelica product may set them: the
        // form hides the card for every other module (and for SSL), and a
        // request that still carries it must not give them Panelica limits.
        if ($request->boolean('res_section')
            && strtolower((string) ($validated['type'] ?? $product->type)) !== 'ssl'
            && in_array(strtolower((string) $product->server_type), ['', 'custom', 'panelica'], true)) {
            $config = is_string($product->config_options)
                ? (json_decode($product->config_options, true) ?: [])
                : ($product->config_options ?? []);
            foreach ([
                'res_disk_mb', 'res_bandwidth_mb', 'res_max_domains', 'res_max_subdomains',
                'res_max_email', 'res_max_db', 'res_max_ftp', 'res_max_cron', 'res_max_containers',
                'res_cpu_percent', 'res_memory_mb', 'res_process_limit', 'res_io_mbs', 'res_iops',
                'res_network_mbit', 'res_inode_quota', 'res_php_memory_mb', 'res_php_exec', 'res_php_upload',
            ] as $k) {
                $v = $request->input($k);
                if ($v !== null && $v !== '') {
                    $config[$k] = (int) $v;
                }
            }
            $config['res_ssh_level'] = $request->input('res_ssh_level', 'none');
            $config['res_quota_mode'] = $request->input('res_quota_mode', 'strict');
            $config['res_modsec'] = $request->input('res_modsec', 'on');
            $config['res_backup'] = $request->input('res_backup', 'on');
            $config['res_managed'] = $request->boolean('res_managed') ? 1 : 0;
            // App Hosting: the app the order installs. Empty means regular hosting.
            $appTpl = strtolower(trim((string) $request->input('panelica_app_template', '')));
            if ($appTpl !== '' && preg_match('/^[a-z0-9][a-z0-9._-]*$/', $appTpl)) {
                $config['panelica_app_template'] = $appTpl;
            } else {
                unset($config['panelica_app_template']);
            }
            $config['panelica_container_plan'] = $request->boolean('panelica_container_plan') ? 1 : 0;
            $config['panelica_app_choose'] = $request->boolean('panelica_app_choose') ? 1 : 0;

            // A product that sells container apps while its plan forbids
            // containers is not a configuration, it is a trap: the customer
            // pays, the panel refuses the app, the account is rolled back, and
            // the error surfaces as a cryptic log line three screens away.
            // The form warns about this in grey text; a warning nobody has to
            // read is not a gate. Saved with 0, exactly that happened live.
            $sellsApps = $config['panelica_container_plan'] || $config['panelica_app_choose']
                || ($config['panelica_app_template'] ?? '') !== '';
            $maxContainers = (int) ($config['res_max_containers'] ?? 0);
            if ($sellsApps && $maxContainers === 0) {
                return back()->withInput()
                    ->with('error', __('admin.products.container_plan_needs_containers'));
            }
            $planId = trim((string) $request->input('panelica_plan_id', ''));
            if ($planId !== '') {
                $config['panelica_plan_id'] = $planId;
            } else {
                unset($config['panelica_plan_id']);
            }
            $product->update(['config_options' => $config]);
        }

        // A product that has just become an SSL certificate keeps none of the
        // Panelica panel config it carried before: those keys describe a
        // hosting plan and would reappear if it were switched back.
        if (($validated['type'] ?? '') === 'ssl') {
            $config = $this->productConfig($product->fresh());
            $changed = false;
            foreach (array_keys($config) as $key) {
                if (str_starts_with($key, 'res_') || str_starts_with($key, 'panelica_')) {
                    unset($config[$key]);
                    $changed = true;
                }
            }
            if ($changed) {
                $product->update(['config_options' => $config]);
            }
        }

        $moduleConfig->saveProductConfig($product->fresh(), $moduleType, $request->all());

        foreach ($this->productPanelModulesFor($panelType) as $panelModule) {
            $panelModule->saveProductPanel($product->fresh(), $request->all());
        }

        // Update pricing. Only a currency the form actually carried: the
        // product form edits the shop currency, and saving it must not reset a
        // legacy row in another currency to the form's defaults.
        foreach (Currency::all() as $currency) {
            if (! $request->has("pricing.{$currency->id}")) {
                continue;
            }

            Pricing::updateOrCreate(
                ['type' => 'product', 'currency_id' => $currency->id, 'rel_id' => $product->id],
                [
                    'monthly_setup' => $request->input("pricing.{$currency->id}.monthly_setup", 0),
                    'quarterly_setup' => $request->input("pricing.{$currency->id}.quarterly_setup", 0),
                    'semiannually_setup' => $request->input("pricing.{$currency->id}.semiannually_setup", 0),
                    'annually_setup' => $request->input("pricing.{$currency->id}.annually_setup", 0),
                    'biennially_setup' => $request->input("pricing.{$currency->id}.biennially_setup", 0),
                    'triennially_setup' => $request->input("pricing.{$currency->id}.triennially_setup", 0),
                    'monthly' => $request->input("pricing.{$currency->id}.monthly", -1),
                    'quarterly' => $request->input("pricing.{$currency->id}.quarterly", -1),
                    'semiannually' => $request->input("pricing.{$currency->id}.semiannually", -1),
                    'annually' => $request->input("pricing.{$currency->id}.annually", -1),
                    'biennially' => $request->input("pricing.{$currency->id}.biennially", -1),
                    'triennially' => $request->input("pricing.{$currency->id}.triennially", -1),
                ]
            );
        }

        return back()->with('success', __('admin.messages.product_updated'));
    }

    public function destroy(Product $product)
    {
        // Retire it instead; delete once every service on it has ended
        // (Product::heldServices, which the licences page asks as well).
        $held = $product->heldServices();

        if ($held > 0) {
            return back()->with('error', __('admin.messages.product_in_use', ['count' => $held]));
        }

        $product->delete();

        return redirect()->route('admin.products.index')->with('success', __('admin.messages.product_deleted'));
    }

    /**
     * Duplicate a product with its prices and open the duplicate for editing.
     *
     * The copy arrives hidden. replicate() carries every column, `hidden`
     * among them, so copying a product that is on sale would have put
     * "<name> - copy" in the customer store at the same prices the moment the
     * button was pressed (CartController::store lists Product::active(), which
     * is hidden = false and retired = false). A duplicate is a draft someone
     * is about to edit - the edit screen it opens on is where it gets its real
     * name and its Hidden box unticked.
     */
    public function copy(Product $product)
    {
        $copy = $product->replicate();
        $copy->name = $product->name.' - copy';
        $copy->slug = UniqueSlug::for(Product::class, $copy->name, 'product');
        $copy->hidden = true;
        $copy->save();

        // A duplicate sells at the same prices as the original.
        Pricing::where('type', 'product')
            ->where('rel_id', $product->id)
            ->get()
            ->each(function (Pricing $pricing) use ($copy) {
                $clone = $pricing->replicate();
                $clone->rel_id = $copy->id;
                $clone->save();
            });

        // And at the same prices for the terms no cycle is named after: a
        // seven-month licence package copied without them would arrive sold
        // on nothing but its named cycles.
        $product->terms()->get()->each(function (\App\Models\ProductTerm $term) use ($copy) {
            $clone = $term->replicate();
            $clone->product_id = $copy->id;
            $clone->save();
        });

        return redirect()->route('admin.products.edit', $copy)
            ->with('success', __('admin.messages.product_copied', ['name' => $copy->name]));
    }

    public function storeInvoiceItemGroup(Request $request)
    {
        InvoiceItemGroup::create($this->validateInvoiceItemGroup($request));

        return back()->with('success', __('admin.products.invoice_item_group_created'));
    }

    public function updateInvoiceItemGroup(Request $request, InvoiceItemGroup $invoiceItemGroup)
    {
        $invoiceItemGroup->update($this->validateInvoiceItemGroup($request, $invoiceItemGroup));

        return back()->with('success', __('admin.products.invoice_item_group_updated'));
    }

    public function destroyInvoiceItemGroup(InvoiceItemGroup $invoiceItemGroup)
    {
        if ($invoiceItemGroup->children()->exists()) {
            return back()->with('error', __('admin.products.invoice_item_group_has_children'));
        }

        DB::transaction(function () use ($invoiceItemGroup) {
            InvoiceProduct::where('invoice_item_group_id', $invoiceItemGroup->id)
                ->update(['invoice_item_group_id' => null]);
            $invoiceItemGroup->delete();
        });

        return back()->with('success', __('admin.products.invoice_item_group_deleted'));
    }

    /**
     * A group has no parent; a subgroup points at a group. There is no third
     * level, and names are unique inside the chosen parent.
     */
    private function validateInvoiceItemGroup(Request $request, ?InvoiceItemGroup $group = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => ['nullable', 'integer', 'exists:invoice_item_groups,id'],
            'type' => ['nullable', Rule::in(['group', 'subgroup'])],
        ]);

        $name = trim($validated['name']);
        $parentId = empty($validated['parent_id']) ? null : (int) $validated['parent_id'];
        $type = $validated['type'] ?? ($parentId === null ? 'group' : 'subgroup');

        if ($type === 'subgroup' && $parentId === null) {
            throw ValidationException::withMessages([
                'parent_id' => __('admin.products.invoice_item_group_parent_invalid'),
            ]);
        }

        if ($type === 'group') {
            $parentId = null;
        }

        if ($parentId !== null) {
            if ($group && $parentId === $group->id) {
                throw ValidationException::withMessages([
                    'parent_id' => __('admin.products.invoice_item_group_parent_invalid'),
                ]);
            }

            $parent = InvoiceItemGroup::findOrFail($parentId);
            if ($parent->parent_id !== null) {
                throw ValidationException::withMessages([
                    'parent_id' => __('admin.products.invoice_item_group_parent_invalid'),
                ]);
            }

            if ($group && $group->children()->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => __('admin.products.invoice_item_group_has_children'),
                ]);
            }
        }

        $duplicate = InvoiceItemGroup::query()
            ->where('name', $name)
            ->when(
                $parentId === null,
                fn ($query) => $query->whereNull('parent_id'),
                fn ($query) => $query->where('parent_id', $parentId)
            )
            ->when($group, fn ($query) => $query->whereKeyNot($group->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => __('admin.products.invoice_item_group_name_taken'),
            ]);
        }

        return ['name' => $name, 'parent_id' => $parentId];
    }

    /**
     * Store a catalog product/service (goods or services for invoicing).
     */
    public function storeInvoiceProduct(Request $request)
    {
        $data = $this->validateInvoiceProduct($request);
        InvoiceProduct::create($data);

        return back()->with('success', __('messages.success.product_service_added'));
    }

    public function updateInvoiceProduct(Request $request, InvoiceProduct $invoiceProduct)
    {
        $data = $this->validateInvoiceProduct($request);
        $invoiceProduct->update($data);

        return back()->with('success', __('messages.success.product_service_updated'));
    }

    public function destroyInvoiceProduct(InvoiceProduct $invoiceProduct)
    {
        $invoiceProduct->delete();

        return back()->with('success', __('messages.success.product_service_deleted'));
    }

    /**
     * @return array{name: string, price: string, unit: ?string, tax_rate: float, tax_label: ?string, invoice_item_group_id: ?int}
     */
    private function validateInvoiceProduct(Request $request): array
    {
        $v = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'unit' => 'nullable|string|max:50',
            'tax_label' => 'nullable|string|max:255',
            'invoice_item_group_id' => ['nullable', 'integer', 'exists:invoice_item_groups,id'],
        ]);

        $taxLabel = $v['tax_label'] ?? null;
        $rule = $taxLabel ? TaxRule::where('name', $taxLabel)->orderBy('id')->first() : null;
        $taxRate = $rule ? (float) $rule->tax_rate : 0.0;

        return [
            'name' => $v['name'],
            'price' => $v['price'],
            'unit' => $v['unit'] ?? null,
            'tax_rate' => $taxRate,
            'tax_label' => $taxLabel,
            'tax_rule_id' => $rule?->id,
            'invoice_item_group_id' => $v['invoice_item_group_id'] ?? null,
        ];
    }
}
