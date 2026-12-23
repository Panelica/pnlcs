<?php

namespace App\Services;

use App\Models\ConfigOption;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceConfigOption;
use App\Models\Upgrade;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Prorated product upgrade/downgrade. Mirrors WHMCS: the customer keeps the
 * same billing date; only the difference between the new and current recurring
 * price, prorated for the days left in the current cycle, is charged (upgrade)
 * or waived (downgrade — no automatic credit, matching the common default).
 */
class UpgradeService
{
    public function __construct(private ProvisioningService $provisioning) {}

    /** @var array<int, \App\Contracts\ServerModuleInterface|null> one module per service, so it asks the panel once */
    private array $fitModules = [];

    /** @var array<string, array{problems: list<string>, warnings: list<string>}> */
    private array $fitCache = [];

    /**
     * What the account has now that the new product could not hold, and what
     * a move would bring that the customer should know (#276), from the
     * service's server module when it can tell; nothing otherwise.
     *
     * @return array{problems: list<string>, warnings: list<string>}
     */
    public function packageFit(Service $service, Product $newProduct): array
    {
        $key = $service->id.':'.$newProduct->id;
        if (isset($this->fitCache[$key])) {
            return $this->fitCache[$key];
        }

        $none = ['problems' => [], 'warnings' => []];
        if (! array_key_exists($service->id, $this->fitModules)) {
            $this->fitModules[$service->id] = $this->provisioning->resolveModule($service);
        }
        $module = $this->fitModules[$service->id];

        if (! $module || ! method_exists($module, 'packageChangeProblems')) {
            return $this->fitCache[$key] = $none;
        }

        try {
            $fit = (array) $module->packageChangeProblems($service, $newProduct);
        } catch (\Throwable $e) {
            // A panel that cannot be asked stops nobody, as before this check.
            Log::warning('UpgradeService::packageFit could not ask the module', ['service' => $service->id, 'error' => $e->getMessage()]);
            $fit = [];
        }

        return $this->fitCache[$key] = [
            'problems' => array_values((array) ($fit['problems'] ?? [])),
            'warnings' => array_values((array) ($fit['warnings'] ?? [])),
        ];
    }

    /**
     * The options a service keeps by itself when it moves to another product,
     * in the shape the order form posts: an option the new product offers too
     * stays as it is; one it offers under the same name (each plan has its
     * own "Remote copy", priced for that plan) is taken with the choice of
     * the same name. A choice the new product has no match for is left out,
     * and an option that needs a choice takes its first.
     *
     * @return array<int, int> option id => sub-option id, or quantity
     */
    public function carriedSelection(Service $service, Product $newProduct): array
    {
        $rows = ServiceConfigOption::with('option', 'sub')->where('service_id', $service->id)->get();
        $raw = [];

        foreach (app(ConfigOptionService::class)->groupsFor($newProduct) as $group) {
            foreach ($group->options as $option) {
                $row = $rows->firstWhere('config_id', $option->id)
                    ?? $rows->first(fn ($r) => $r->option && $r->option->option_name === $option->option_name);

                if ($option->isQuantity()) {
                    if ($row) {
                        $raw[$option->id] = max(1, (int) $row->qty);
                    }
                } elseif ($option->isCheckbox()) {
                    if ($row) {
                        $raw[$option->id] = 1;
                    }
                } else {
                    $sub = $row
                        ? ($option->subs->firstWhere('id', (int) $row->option_id)
                            ?? $option->subs->first(fn ($s) => $row->sub && $s->option_name === $row->sub->option_name))
                        : null;
                    $sub ??= $option->subs->first();
                    if ($sub) {
                        $raw[$option->id] = (int) $sub->id;
                    }
                }
            }
        }

        return $raw;
    }

    /**
     * A selection for the new product as rows to store on the service, at the
     * new product's prices; a choice the service already has keeps the price
     * it has.
     *
     * @param  array<int, mixed>  $raw  option id => sub-option id, or quantity
     * @return array<int, array{option_id: int, sub_id: ?int, qty: int, unit_price: float, label: string}>
     *
     * @throws ValidationException
     */
    public function selectionPayload(Service $service, Product $newProduct, array $raw): array
    {
        $options = app(ConfigOptionService::class);
        $payload = $options->toCartPayload($options->normalise($newProduct, $raw, $service->billing_cycle ?: 'Monthly'));
        $rows = ServiceConfigOption::where('service_id', $service->id)->get();

        foreach ($payload as &$line) {
            $same = $rows->first(fn ($r) => (int) $r->config_id === (int) $line['option_id'] && (int) $r->option_id === (int) $line['sub_id']);
            if ($same) {
                $line['unit_price'] = (float) $same->unit_price;
            }
        }

        return $payload;
    }

    /**
     * The carried selection as rows; a choice that cannot be sold on the service's cycle is left out.
     *
     * @return array<int, array{option_id: int, sub_id: ?int, qty: int, unit_price: float, label: string}>
     */
    private function carriedPayload(Service $service, Product $newProduct): array
    {
        $raw = $this->carriedSelection($service, $newProduct);

        for ($tries = count($raw); $tries >= 0; $tries--) {
            try {
                return $this->selectionPayload($service, $newProduct, $raw);
            } catch (ValidationException $e) {
                $refused = array_map(fn ($key) => (int) str_replace('config_options.', '', (string) $key), array_keys($e->errors()));
                if (array_intersect_key($raw, array_flip($refused)) === []) {
                    break;
                }
                $raw = array_diff_key($raw, array_flip($refused));
            }
        }

        return [];
    }

    /** @param  array<int, array{option_id: int, sub_id: ?int, qty: int, unit_price: float, label: string}>  $payload */
    private static function payloadTotal(array $payload): float
    {
        return round(array_sum(array_map(fn ($line) => (float) $line['unit_price'] * max(1, (int) $line['qty']), $payload)), 2);
    }

    /**
     * The configurable-option money that survives a move to another product,
     * and the rows that do not because the new product does not offer them.
     * Only for a change asked before selections were kept on the upgrade.
     *
     * @return array{total: float, drop: array<int, int>}
     */
    private function optionsAfterChange(Service $service, Product $newProduct): array
    {
        $offered = app(ConfigOptionService::class)
            ->groupsFor($newProduct)
            ->flatMap(fn ($group) => $group->options->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        $total = 0.0;
        $drop = [];

        foreach (ServiceConfigOption::where('service_id', $service->id)->get() as $chosen) {
            if (! in_array((int) $chosen->config_id, $offered, true)) {
                $drop[] = (int) $chosen->id;

                continue;
            }

            $total += (float) $chosen->unit_price * max(1, (int) $chosen->qty);
        }

        return ['total' => round($total, 2), 'drop' => $drop];
    }

    /**
     * Whether a service can be moved onto this product at all.
     *
     * A package change is carried out by the service's own provisioning
     * module, so the new product has to be provisioned by the same one. The
     * upgrade screen offered every active product, so a shared-hosting
     * customer could pick a VPS: the hosting module was asked to apply a VPS
     * plan it knows nothing about, the change failed at the server, and
     * billing - which is authoritative in apply() - moved the service onto
     * the VPS price anyway.
     *
     * Within the module, the operator may name the packages a product can
     * move to (Admin > Products > Upgrade packages). When they have, only
     * those; when they have not, any package of the same module, so an
     * install without a list keeps offering upgrades. A product whose
     * customers may not move at all (allow_upgrades off) moves nowhere, the
     * list kept for when it is switched back on.
     */
    public function canMoveTo(Service $service, Product $newProduct): bool
    {
        $service->loadMissing('product');
        $current = $service->product;

        if (! $current || strtolower((string) $current->server_type) !== strtolower((string) $newProduct->server_type)) {
            return false;
        }

        if ($current->allow_upgrades === false) {
            return false;
        }

        $paths = $this->upgradePathIds($current);

        return $paths === [] || in_array((int) $newProduct->id, $paths, true);
    }

    /** @var array<int, list<int>> per request, so the upgrade screen asks once per product */
    private array $pathCache = [];

    /** @return list<int> */
    private function upgradePathIds(Product $product): array
    {
        return $this->pathCache[$product->id] ??= $product->upgradeProducts()
            ->pluck('products.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Move a service onto another package, the way the client area does it.
     *
     * A positive prorated difference is invoiced and applied when that invoice
     * is paid; a downgrade or a like-for-like change is applied at once. The
     * API used to write product_id and nothing else, which left the customer
     * on a bigger plan at the old price with a server that had not been told.
     *
     * @param  array<int, mixed>|null  $chosenOptions  option id => sub-option id, or quantity, as chosen on the change page; null for those carried over
     * @return array{success: bool, message: ?string, upgrade: ?Upgrade, invoice: ?Invoice, applied: bool}
     */
    public function requestProductChange(Service $service, Product $newProduct, ?array $chosenOptions = null): array
    {
        $refuse = fn (string $message) => [
            'success' => false, 'message' => $message,
            'upgrade' => null, 'invoice' => null, 'applied' => false,
        ];

        if (in_array(strtolower((string) $service->status), ['terminated', 'cancelled', 'fraud'], true)) {
            return $refuse(__('client.services.not_live_for_action'));
        }

        if ($newProduct->hidden || $newProduct->retired) {
            return $refuse(__('client.cart.product_unavailable'));
        }

        if ((int) $newProduct->id === (int) $service->product_id) {
            return $refuse(__('messages.error.already_on_this_product'));
        }

        if (! $this->canMoveTo($service, $newProduct)) {
            return $refuse(__('client.cart.product_unavailable'));
        }

        // What the account has must fit the new package: the panel limits what
        // is created, not what exists, so three apps would stay on a two-app
        // package (#276). Staff changing a service's product on its admin page
        // do not come through here.
        $fit = $this->packageFit($service, $newProduct);
        if ($fit['problems'] !== []) {
            return $refuse(__('client.services.package_does_not_fit', ['problems' => implode(' ', $fit['problems'])]));
        }

        // r119-pending: one move at a time. Nothing used to check, so a second
        // click - or a reload of the confirmation - raised a second upgrade and
        // a second prorated invoice for the same move. Both were payable, and
        // paying the second charged again for something already bought.
        $waiting = Upgrade::where('type', 'product')
            ->where('rel_id', $service->id)
            ->where('status', 'pending')
            ->get();

        foreach ($waiting as $pending) {
            // r119-stale: a move whose invoice was cancelled is not waiting for
            // anything, and must not lock the customer out of changing package
            // for good. Only an invoice they can still pay counts.
            if ($this->payableInvoiceFor($pending)) {
                return $refuse(__('messages.error.upgrade_already_pending'));
            }

            $pending->update(['status' => 'cancelled']);
        }

        if ($service->hasOpenRenewalInvoice()) {
            return $refuse(__('messages.error.upgrade_after_renewal_paid'));
        }

        // The options on the new product: what the customer chose on the
        // change page (refused there when not valid), or the ones carried over.
        $selection = $chosenOptions !== null
            ? array_column($this->selectionPayload($service, $newProduct, $chosenOptions), null, 'option_id')
            : array_column($this->carriedPayload($service, $newProduct), null, 'option_id');
        $selection = array_map(fn ($line) => $line['sub_id'] !== null && ! ConfigOption::find($line['option_id'])?->isQuantity() ? (int) $line['sub_id'] : (int) $line['qty'], $selection);

        $calc = $this->calculateProration($service, $newProduct, $selection);

        if (! $calc['available']) {
            return $refuse(($calc['choose_an_option'] ?? false)
                ? __('client.cart.choose_an_option')
                : __('messages.error.upgrade_not_available_for_cycle'));
        }

        $service->loadMissing('product', 'client');
        $currentName = $service->product->name ?? 'Current plan';

        $upgrade = Upgrade::create([
            'client_id' => $service->client_id,
            'type' => 'product',
            'rel_id' => $service->id,
            'original_value' => $service->product_id,
            'new_value' => $newProduct->id,
            'options' => json_encode($selection),
            'amount' => $calc['prorated_diff'],
            'status' => 'pending',
        ]);

        if ($calc['prorated_diff'] > 0.009) {
            $invoice = app(InvoiceService::class)->createInvoice($service->client, [[
                'type' => 'Upgrade',
                'rel_id' => $upgrade->id,
                'description' => "Upgrade: {$currentName} -> {$newProduct->name} (".cycle_label($service->billing_cycle, $service->client?->language).") - prorated for {$calc['remaining_days']} days - {$service->domain}",
                'amount' => $calc['prorated_diff'],
                'taxed' => $newProduct->tax ?? true,
            ]], ['notes' => 'Prorated product upgrade charge.']);

            return [
                'success' => true, 'message' => null,
                'upgrade' => $upgrade, 'invoice' => $invoice, 'applied' => false,
            ];
        }

        // A downgrade or a like-for-like change costs nothing, so it happens
        // now - unless the server refuses it (what the account holds does not
        // fit the smaller package): nothing has been paid, so nothing obliges
        // billing to go ahead, and the customer stays on the package and the
        // price they have.
        $applied = $this->apply($upgrade, true);
        if (! $applied['success']) {
            $upgrade->update(['status' => 'cancelled']);

            return $refuse(__('client.services.package_change_refused', ['reason' => trim((string) ($applied['message'] ?? ''))]));
        }

        return [
            'success' => true, 'message' => null,
            'upgrade' => $upgrade, 'invoice' => null, 'applied' => true,
        ];
    }

    /**
     * Whether the customer still has an invoice they can pay for this move.
     */
    private function payableInvoiceFor(Upgrade $upgrade): bool
    {
        return InvoiceItem::where('type', 'Upgrade')
            ->where('rel_id', $upgrade->id)
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', ['draft', 'unpaid', 'overdue']))
            ->exists();
    }

    /**
     * @param  array<int, mixed>|null  $selection  the options on the new product; null for those carried over
     * @return array{available: bool, choose_an_option?: bool, new_recurring?: float, current_recurring?: float,
     *               remaining_days?: int, cycle_days?: int, prorated_diff?: float}
     */
    public function calculateProration(Service $service, Product $newProduct, ?array $selection = null): array
    {
        $cycle = $service->billing_cycle ?: 'Monthly';
        $basePrice = $newProduct->priceFor($cycle);

        if ($basePrice === null) {
            return ['available' => false];
        }

        // What the service will actually renew at: the new package plus the
        // options it still offers. The current amount already includes options,
        // so comparing it against a bare base price understates the difference.
        $newRecurring = round($basePrice + self::payloadTotal($selection !== null
            ? $this->selectionPayload($service, $newProduct, $selection)
            : $this->carriedPayload($service, $newProduct)), 2);

        // Priced by its options, and none that costs anything is chosen: a
        // change of package would make the service free.
        if ($newRecurring <= 0 && $newProduct->pricedByOptions()) {
            return ['available' => false, 'choose_an_option' => true];
        }

        $currentRecurring = (float) $service->amount;
        $cycleDays = BillingCycleHelper::cycleDays($cycle);

        $due = $service->next_due_date
            ? Carbon::parse($service->next_due_date)->startOfDay()
            : now()->startOfDay();
        $remainingDays = max(0, (int) now()->startOfDay()->diffInDays($due, false));

        // Every day already paid for, not at most one cycle: a service renewed
        // early is paid up for two cycles or more, and capping the factor at 1
        // charged the new price for the first of them only.
        $factor = $cycleDays > 0 ? $remainingDays / $cycleDays : 1.0;
        $proratedDiff = round(($newRecurring - $currentRecurring) * $factor, 2);

        return [
            'available' => true,
            'new_recurring' => $newRecurring,
            'current_recurring' => $currentRecurring,
            'remaining_days' => $remainingDays,
            'cycle_days' => $cycleDays,
            'prorated_diff' => $proratedDiff,
        ];
    }

    /**
     * Apply a pending upgrade: change the module package, repoint the service to
     * the new product and set its new recurring amount (billing date unchanged),
     * then mark the upgrade completed. Idempotent on already-completed upgrades.
     * With $serverMustAgree a refusal of the server's module changes nothing.
     *
     * @return array{success: bool, module?: bool, message?: string}
     */
    public function apply(Upgrade $upgrade, bool $serverMustAgree = false): array
    {
        if ($upgrade->status === 'completed') {
            return ['success' => true, 'message' => 'Already applied.'];
        }

        // Options raised on the same product (OptionUpgradeService).
        if ($upgrade->type === OptionUpgradeService::TYPE) {
            return app(OptionUpgradeService::class)->apply($upgrade);
        }

        $service = Service::find($upgrade->rel_id);
        $newProduct = Product::with('pricing')->find($upgrade->new_value);

        if (! $service || ! $newProduct) {
            Log::error('UpgradeService::apply — service or product missing', [
                'upgrade' => $upgrade->id, 'service' => $upgrade->rel_id, 'product' => $upgrade->new_value,
            ]);

            return ['success' => false, 'message' => 'Service or product not found.'];
        }

        if ($upgrade->options !== null) {
            return $this->applyWithSelection($upgrade, $service, $newProduct, $serverMustAgree);
        }

        // Best-effort module package change; billing state is authoritative even
        // if the control panel call fails (the customer has paid).
        $moduleOk = false;
        try {
            $result = $this->provisioning->changePackage($service, $newProduct);
            $moduleOk = (bool) ($result['success'] ?? false);
            // A change nobody paid for stops here when the service is on a
            // server and its module says no.
            if (! $moduleOk && $serverMustAgree && $service->server_id && $this->provisioning->resolveModule($service)) {
                return ['success' => false, 'module' => false, 'message' => (string) ($result['message'] ?? '')];
            }
            if (! $moduleOk) {
                Log::warning('UpgradeService::apply — changePackage did not succeed', [
                    'upgrade' => $upgrade->id, 'result' => $result,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('UpgradeService::apply — changePackage threw: '.$e->getMessage(), ['upgrade' => $upgrade->id]);
        }

        $newRecurring = $newProduct->priceFor($service->billing_cycle ?: 'Monthly')
            ?? (float) $service->amount;

        // Options the new product does not offer are dropped rather than left
        // attached to a package that cannot provide them.
        $options = $this->optionsAfterChange($service, $newProduct);

        if ($options['drop'] !== []) {
            ServiceConfigOption::whereIn('id', $options['drop'])->delete();
        }

        $service->update([
            'product_id' => $newProduct->id,
            'amount' => round($newRecurring + $options['total'], 2),
        ]);

        $upgrade->update(['status' => 'completed']);

        return ['success' => true, 'module' => $moduleOk];
    }

    /**
     * Apply a change that keeps its options on the upgrade: the service's
     * options become that selection first, so the module moves the package
     * and its add-ons to what the service now sells. A refusal the change
     * must respect ($serverMustAgree) puts everything back.
     *
     * @return array{success: bool, module?: bool, message?: string}
     */
    private function applyWithSelection(Upgrade $upgrade, Service $service, Product $newProduct, bool $serverMustAgree): array
    {
        $selection = json_decode((string) $upgrade->options, true);
        try {
            $payload = $this->selectionPayload($service, $newProduct, is_array($selection) ? $selection : []);
        } catch (ValidationException $e) {
            // Withdrawn between the request and the payment: what still can be kept.
            Log::warning('UpgradeService::apply - the chosen options can no longer be sold as asked', ['upgrade' => $upgrade->id, 'errors' => $e->errors()]);
            $payload = $this->carriedPayload($service, $newProduct);
        }

        $newRecurring = $newProduct->priceFor($service->billing_cycle ?: 'Monthly') ?? (float) $service->amount;

        DB::beginTransaction();
        try {
            ServiceConfigOption::where('service_id', $service->id)->delete();
            app(ConfigOptionService::class)->attachToService($service, $payload);

            $result = $this->provisioning->changePackage($service, $newProduct);
            $moduleOk = (bool) ($result['success'] ?? false);

            if (! $moduleOk && $serverMustAgree && $service->server_id && $this->provisioning->resolveModule($service)) {
                DB::rollBack();

                return ['success' => false, 'module' => false, 'message' => (string) ($result['message'] ?? '')];
            }
            if (! $moduleOk) {
                Log::warning('UpgradeService::apply — changePackage did not succeed', ['upgrade' => $upgrade->id, 'result' => $result]);
            }

            $amount = round($newRecurring + self::payloadTotal($payload), 2);
            // The options that made the price were withdrawn before the
            // payment: what the service paid until now, not nothing.
            if ($amount <= 0 && $newProduct->pricedByOptions()) {
                $amount = (float) $service->amount;
            }

            $service->update(['product_id' => $newProduct->id, 'amount' => $amount]);
            $upgrade->update(['status' => 'completed']);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return ['success' => true, 'module' => $moduleOk];
    }
}
