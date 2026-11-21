<?php

namespace App\Http\Controllers\Admin;

use App\Constants\Permissions;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Services\BillingCycleHelper;
use App\Services\ProductCreator;
use App\Services\ServerAccountSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Server sync: every account on a server next to the billing service that
 * manages it, and the ones without one imported in a batch.
 */
class ServerSyncController extends Controller
{
    public function __construct(private ServerAccountSync $sync) {}

    public function show(Request $request, Server $server): View
    {
        $module = $this->sync->moduleFor($server);
        abort_unless($module !== null, 404);

        $error = null;
        try {
            $rows = $this->sync->rows($server, $module, (array) $request->session()->get($this->priceListKey($server), []));
        } catch (\Throwable $e) {
            $rows = [];
            $error = $e->getMessage();
        }

        $products = $this->sync->products($server);

        // What an account can be linked to instead of creating a duplicate:
        // the linkable services no account on this server is linked to yet.
        $taken = collect($rows)->pluck('service')->filter()->pluck('id')->all();
        $linkableServices = $this->sync->linkableServices($server)
            ->whereNotIn('id', $taken)
            ->orderBy('domain')
            ->get(['id', 'domain', 'client_id']);

        return view('admin.config.server-sync', [
            'linkableServices' => $linkableServices,
            'server' => $server,
            'rows' => $rows,
            'error' => $error,
            'products' => $products,
            'clients' => Client::orderBy('company_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'company_name', 'email']),
            'productCycles' => $this->productCycles($products),
            'cycleNames' => implode(', ', [...ProductCreator::CYCLES, '2months … 11months']),
            'priceListColumns' => ServerAccountSync::PRICE_LIST_COLUMNS,
            'priceListCount' => count((array) $request->session()->get($this->priceListKey($server), [])),
            'canImport' => $this->mayImport(),
        ]);
    }

    /**
     * Keeps an uploaded price list for this server for the session, so the
     * rows it names open with their client, price, cycle and renewal filled.
     */
    public function priceList(Request $request, Server $server): RedirectResponse
    {
        abort_unless($this->sync->moduleFor($server) !== null, 404);

        if ($request->boolean('clear')) {
            $request->session()->forget($this->priceListKey($server));

            return redirect()->route('admin.config.servers.sync', $server);
        }

        $request->validate(['price_list' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);
        $rows = $this->sync->readPriceList($request->file('price_list')->getRealPath());
        $request->session()->put($this->priceListKey($server), $rows);

        return redirect()->route('admin.config.servers.sync', $server)
            ->with('success', __('admin.server_sync.price_list_loaded', ['count' => count($rows)]));
    }

    public function import(Request $request, Server $server): RedirectResponse
    {
        $module = $this->sync->moduleFor($server);
        abort_unless($module !== null, 404);
        abort_unless($this->mayImport(), 403);

        $productIds = $this->sync->products($server)->pluck('id')->all();

        // Checking a row enables every input in it, so each row posts both its
        // billing fields and a link field. A row is one or the other: an empty
        // link field means "create a new service" and is dropped, and a row
        // that names a service to link drops its billing fields, which belong
        // to the service that already exists and would otherwise have to be
        // filled in only to be ignored.
        $link = collect((array) $request->input('link'))
            ->filter(fn ($pick) => is_array($pick) && filled($pick['service_id'] ?? null));
        $request->merge([
            'link' => $link->all(),
            'rows' => collect((array) $request->input('rows'))->diffKeys($link)->all(),
        ]);

        $validated = $request->validate([
            // Either mode: rows create a new service per account, link claims
            // an existing service for the account instead.
            'rows' => ['required_without:link', 'array', 'max:100'],
            'rows.*.client_id' => ['required', 'integer', Rule::exists('clients', 'id')],
            'rows.*.product_id' => ['required', 'integer', Rule::in($productIds)],
            'rows.*.billing_cycle' => ['required', 'string', BillingCycleHelper::rule()],
            'rows.*.amount' => ['required', 'numeric', 'min:0'],
            'rows.*.next_due_date' => ['nullable', 'date'],
            'link' => ['nullable', 'array', 'max:100'],
            // Only what the page offered: a service of another module's product,
            // or one assigned to another server, is not this account's.
            'link.*.service_id' => ['required', 'integer', Rule::in($this->sync->linkableServices($server)->pluck('id')->all())],
        ], [], ['rows' => __('admin.server_sync.selection'), 'link' => __('admin.server_sync.selection')]);

        // The accounts are read again, so only what is on the server now is imported.
        $accounts = collect($this->sync->accounts($server, $module))->keyBy('id');
        set_time_limit(300);

        $imported = 0;
        $linked = 0;
        $errors = [];
        $by = auth('admin')->user()?->full_name ?: 'admin';

        foreach ($validated['link'] ?? [] as $accountId => $pick) {
            $account = $accounts->get((string) $accountId);
            if (! $account) {
                $errors[] = __('admin.server_sync.account_gone', ['account' => $accountId]);

                continue;
            }

            $result = $this->sync->linkExisting($server, $module, $account, Service::findOrFail($pick['service_id']), $by);
            $result['success'] ? $linked++ : $errors[] = $result['message'];
        }

        foreach ($validated['rows'] ?? [] as $accountId => $billing) {
            $account = $accounts->get((string) $accountId);
            if (! $account) {
                $errors[] = __('admin.server_sync.account_gone', ['account' => $accountId]);

                continue;
            }

            $result = $this->sync->import($server, $module, $account, $billing, $by);
            $result['success'] ? $imported++ : $errors[] = $result['message'];
        }

        $redirect = redirect()->route('admin.config.servers.sync', $server);
        $messages = [];
        if ($imported > 0) {
            $messages[] = __('admin.server_sync.imported', ['count' => $imported]);
        }
        if ($linked > 0) {
            $messages[] = __('admin.server_sync.linked', ['count' => $linked]);
        }
        if ($messages !== []) {
            $redirect->with('success', implode(' · ', $messages));
        }

        return $errors === [] ? $redirect : $redirect->with('error', implode(' · ', $errors));
    }

    /**
     * Importing writes client services and takes over server accounts: the
     * permissions adding and linking a single service ask for.
     */
    private function mayImport(): bool
    {
        $admin = auth('admin')->user();

        return (bool) ($admin?->hasPermission(Permissions::EDIT_CLIENTS) && $admin->hasPermission(Permissions::MANAGE_SERVICES));
    }

    /**
     * The cycles each product sells, with their labels, for the cycle list to
     * follow the product picked on a row; '' holds the list for no product.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int|string, list<array{value: string, label: string}>>
     */
    private function productCycles(Collection $products): array
    {
        $options = fn (array $cycles): array => array_map(fn (string $cycle) => ['value' => $cycle, 'label' => cycle_label($cycle)], $cycles);

        return ['' => $options($this->sync->cyclesFor(null))]
            + $products->mapWithKeys(fn ($product) => [$product->id => $options($this->sync->cyclesFor($product))])->all();
    }

    private function priceListKey(Server $server): string
    {
        return 'server_sync_price_list.'.$server->id;
    }
}
