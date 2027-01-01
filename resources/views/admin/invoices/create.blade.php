@extends('admin.layouts.app')
@section('title', __('admin.invoices.create_invoice'))
@section('content')

<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;">
    <h1>{{ __('admin.invoices.create_invoice') }}</h1>
    <a href="{{ route('admin.invoices.index') }}" class="btn btn-default btn-sm">&larr; {{ __('admin.invoices.back_to_invoices') }}</a>
</div>

@if($errors->any())
<div style="padding:10px 15px;background:#f2dede;border:1px solid #ebccd1;border-radius:4px;color:#a94442;margin-bottom:15px;font-size:13px;">
    @foreach($errors->all() as $error)<div>&bull; {{ $error }}</div>@endforeach
</div>
@endif

<div x-data="invoiceBuilder()">
<form method="POST" action="{{ route('admin.invoices.store') }}">
    @csrf

    <div style="display:grid;grid-template-columns:2fr 1fr;gap:15px;">

        {{-- Left column --}}
        <div>
            <div class="card" style="margin-bottom:15px;">
                <div class="card-header"><strong>{{ __('admin.invoices.client') }}</strong></div>
                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.invoices.select_client') }} <span style="color:#d9534f;">*</span></label>
                        <select name="client_id" required class="form-control" @change="setClient($event.target.value)">
                            <option value="">{{ __('admin.invoices.choose_client') }}</option>
                            @foreach($clients as $client)
                            <option value="{{ $client->id }}" data-rate="{{ $client->billing_tax_rate }}" data-label="{{ $client->billing_tax_label }}" data-rates="{{ $client->billing_tax_rates->toJson() }}" data-due-days="{{ $client->billing_due_days }}" data-due-eom="{{ $client->billing_due_eom ? 1 : 0 }}" {{ old('client_id', $selectedClient?->id) == $client->id ? 'selected' : '' }}>
                                {{ $client->select_label }}
                            </option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            {{-- #564: the client's own services, addons and domains, billed by the renewal run's code --}}
            <div class="card" style="margin-bottom:15px;" x-data="{ itemsOpen: false }">
                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;cursor:pointer;" @click="itemsOpen = !itemsOpen" :aria-expanded="itemsOpen.toString()" aria-controls="client-items-body" role="button" tabindex="0" @keydown.enter.prevent="itemsOpen = !itemsOpen" @keydown.space.prevent="itemsOpen = !itemsOpen">
                    <strong>{{ __('admin.invoices.client_items') }}</strong>
                    <span style="font-size:12px;color:#666;">
                        <span x-show="!itemsOpen">{{ __('admin.invoices.show_client_items') }}</span>
                        <span x-show="itemsOpen" x-cloak>{{ __('admin.invoices.hide_client_items') }}</span>
                        <span aria-hidden="true" :style="'display:inline-block;margin-left:6px;transition:transform .15s;transform:rotate(' + (itemsOpen ? 180 : 0) + 'deg)'">&#9662;</span>
                    </span>
                </div>
                <div class="card-body" id="client-items-body" x-show="itemsOpen" x-cloak>
                    <p style="margin:0 0 10px;font-size:12px;color:#777;">{{ __('admin.invoices.client_items_help') }}</p>
                    <div x-show="itemsState === 'idle'" style="font-size:13px;color:#999;">{{ __('admin.invoices.client_items_pick_client') }}</div>
                    <div x-show="itemsState === 'loading'" x-cloak style="font-size:13px;color:#999;">{{ __('admin.invoices.client_items_loading') }}</div>
                    <div x-show="itemsState === 'failed'" x-cloak style="font-size:13px;color:#a94442;">{{ __('admin.invoices.client_items_failed') }}</div>
                    <div x-show="itemsState === 'ready' && !hasClientItems()" x-cloak style="font-size:13px;color:#999;">{{ __('admin.invoices.client_items_none') }}</div>
                    <template x-if="itemsState === 'ready'">
                        <div>
                            @foreach($itemKinds as $kind => $kindLabel)
                            <div x-show="(clientItems['{{ $kind }}'] || []).length" style="margin-bottom:8px;">
                                <div style="font-size:12px;font-weight:600;color:#555;margin-bottom:4px;">{{ $kindLabel }}</div>
                                <template x-for="it in (clientItems['{{ $kind }}'] || [])" :key="'{{ $kind }}-' + it.id">
                                    <label style="display:flex;align-items:baseline;gap:8px;padding:3px 0;font-size:13px;font-weight:normal;margin:0;" :style="it.open_invoice ? 'color:#999;' : ''">
                                        <input type="checkbox" name="{{ $kind }}[]" :value="it.id" x-model.number="chosen['{{ $kind }}']" :disabled="!!it.open_invoice" @change="$nextTick(() => recalculate())">
                                        <span style="flex:1;" x-text="it.description"></span>
                                        <span x-show="it.open_invoice" style="font-size:12px;" x-text="openInvoiceText.replace(':num', it.open_invoice)"></span>
                                        <span style="font-family:monospace;white-space:nowrap;" x-text="currencyPrefix + Number(it.amount).toFixed(2) + currencySuffix"></span>
                                    </label>
                                </template>
                            </div>
                            @endforeach
                        </div>
                    </template>
                </div>
            </div>

            <div class="card" style="margin-bottom:15px;">
                <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;">
                    <strong>{{ __('admin.invoices.line_items') }}</strong>
                    <button type="button" @click="addItem()" class="btn btn-default btn-xs">+ {{ __('admin.invoices.add_item') }}</button>
                </div>
                <div class="card-body">
                    <table style="width:100%;border-collapse:collapse;font-size:13px;">
                        <thead>
                            <tr style="border-bottom:1px solid #ddd;">
                                <th style="padding:6px 8px;text-align:left;font-weight:600;color:#555;">{{ __('common.table.description') }}</th>
                                <th style="padding:6px 8px;text-align:center;font-weight:600;color:#555;width:70px;">{{ __('common.table.qty') }}</th>
                                <th style="padding:6px 8px;text-align:center;font-weight:600;color:#555;width:60px;">{{ __('admin.invoices.unit') }}</th>
                                <th style="padding:6px 8px;text-align:center;font-weight:600;color:#555;width:70px;">{{ __('common.table.tax') }}</th>
                                <th style="padding:6px 8px;text-align:right;font-weight:600;color:#555;width:110px;">{{ __('admin.invoices.price') }}</th>
                                <th style="padding:6px 8px;text-align:right;font-weight:600;color:#555;width:100px;">{{ __('common.table.total') }}</th>
                                <th style="width:30px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="(item, index) in items" :key="index">
                                <tr style="border-bottom:1px solid #f5f5f5;">
                                    <td style="padding:6px 8px;">
                                        <input type="text" :id="'desc-input-' + index" :name="`items[${index}][description]`" x-model="item.description"
                                               @input="onTyping(index, item.description)" @keydown.arrow-down.prevent="move(index, 1)"
                                               @keydown.arrow-up.prevent="move(index, -1)" @keydown.enter.prevent="pickActive(index)"
                                               @keydown.escape="item.show = false" @blur="setTimeout(() => item.show = false, 150)"
                                               placeholder="{{ __('admin.invoices.description_placeholder') }}" required class="form-control" style="font-size:13px;">
                                        <div x-show="item.show && matchesFor(item.description).length"
                                             x-cloak :style="item.dd ? 'position:fixed;top:' + item.dd.bottom + 'px;left:' + item.dd.left + 'px;width:' + item.dd.width + 'px;z-index:9999;background:#fff;border:1px solid #ccc;border-radius:4px;box-shadow:0 4px 12px rgba(0,0,0,0.2);' : 'display:none;'">
                                            <div style="overflow-y:auto;max-height:220px;">
                                            <template x-for="(p, i) in pageList(item)" :key="p.name">
                                                <div @mousedown.prevent="select(index, p)"
                                                     @mouseenter="item.active = i"
                                                     :style="'padding:7px 10px;cursor:pointer;font-size:13px;' + (i === item.active ? 'background:#f0f6ff;' : '')">
                                                    <span x-text="p.name" style="font-weight:600;"></span>
                                                    <span x-show="p.unit" style="color:#999;margin-left:6px;" x-text="p.unit"></span>
                                                    <span x-show="p.amount != null" style="color:#777;float:right;" x-text="p.amount != null ? currencyPrefix + Number(p.amount).toFixed(2) + currencySuffix : ''"></span>
                                                </div>
                                            </template>
                                            </div>
                                            <div x-show="totalPages(item) > 1" style="display:flex;align-items:center;justify-content:space-between;padding:5px 8px;border-top:1px solid #eee;font-size:12px;background:#fafafa;">
                                                <button type="button" @click.prevent="prevPage(item)" :disabled="item.page <= 1"
                                                        style="border:1px solid #ccc;background:#fff;padding:2px 8px;border-radius:3px;cursor:pointer;font-size:12px;">&laquo;</button>
                                                <span style="color:#666;" x-text="item.page + ' / ' + totalPages(item)"></span>
                                                <button type="button" @click.prevent="nextPage(item)" :disabled="item.page >= totalPages(item)"
                                                        style="border:1px solid #ccc;background:#fff;padding:2px 8px;border-radius:3px;cursor:pointer;font-size:12px;">&raquo;</button>
                                            </div>
                                        </div>
                                    </td>
                                    <td style="padding:6px 8px;text-align:center;">
                                        <input type="number" :name="`items[${index}][qty]`" x-model.number="item.qty"
                                               @input="recalculate()" placeholder="1" step="1" min="1"
                                               class="form-control" style="font-size:13px;text-align:center;width:64px;">
                                    </td>
                                    <td style="padding:6px 8px;text-align:center;">
                                        <input type="text" :name="`items[${index}][unit]`" x-model="item.unit"
                                               placeholder="jed." class="form-control" style="font-size:13px;text-align:center;width:64px;">
                                    </td>
                                    <td style="padding:6px 8px;text-align:center;">
                                        <select :id="'tax-select-' + index" :name="`items[${index}][tax_label]`" x-model="item.tax_label"
                                                @change="syncItemTax(index)" class="form-control"
                                                style="font-size:13px;text-align:center;min-width:120px;">
                                            <option value="">0%</option>
                                            <template x-for="r in rateOptions()" :key="r.name">
                                                <option :value="r.name" x-text="r.name"></option>
                                            </template>
                                        </select>
                                        <input type="hidden" :name="`items[${index}][tax_rate]`" :value="item.tax_rate">
                                        <input type="hidden" :name="`items[${index}][tax_rule_id]`" :value="item.tax_rule_id || ''">
                                    </td>
                                    <td style="padding:6px 8px;">
                                        <input type="number" :name="`items[${index}][amount]`" x-model.number="item.amount"
                                               @input="recalculate()" placeholder="0.00" step="0.01" min="0" required
                                               class="form-control" style="font-size:13px;text-align:right;">
                                    </td>
                                    <td style="padding:6px 8px;text-align:right;white-space:nowrap;color:#333;font-family:monospace;font-size:13px;">
                                        <span x-text="currencyPrefix + lineTotal(item).toFixed(2) + currencySuffix">0.00</span>
                                    </td>
                                    <td style="padding:6px 4px;text-align:center;">
                                        <button type="button" @click="removeItem(index)" x-show="items.length > 1 || chosenCount() > 0"
                                                style="background:none;border:none;color:#d9534f;cursor:pointer;font-size:16px;padding:0 2px;">&times;</button>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><strong>{{ __('admin.invoices.notes') }}</strong></div>
                <div class="card-body">
                    <div class="form-group" style="margin:0;">
                        <textarea name="notes" rows="3" placeholder="{{ __('admin.invoices.notes_placeholder') }}" class="form-control">{{ old('notes') }}</textarea>
                    </div>
                </div>
            </div>
        </div>

        {{-- Right column --}}
        <div>
            <div class="card" style="margin-bottom:15px;">
                <div class="card-header"><strong>{{ __('admin.invoices.dates') }}</strong></div>
                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.invoices.invoice_date') }} <span style="color:#d9534f;">*</span></label>
                        <input type="date" name="date" required value="{{ old('date', app(\App\Support\BusinessClock::class)->today()) }}" class="form-control" @change="setDueDate()">
                    </div>
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.invoices.due_date') }} <span style="color:#d9534f;">*</span></label>
                        <input type="date" name="due_date" required value="{{ old('due_date', $defaultDueDate ?? \Carbon\Carbon::parse(app(\App\Support\BusinessClock::class)->today())->addDays($dueDays ?? 14)->toDateString()) }}" class="form-control">
                    </div>
                </div>
            </div>

            <div class="card" style="margin-bottom:15px;">
                <div class="card-header"><strong>{{ __('admin.invoices.payment_method') }}</strong></div>
                <div class="card-body">
                    <div class="form-group" style="margin:0;">
                        <select name="payment_method" class="form-control">
                            @foreach($gateways as $gw)
                            <option value="{{ $gw }}" {{ old('payment_method', $defaultPaymentMethod ?? '') == $gw ? 'selected' : '' }}>{{ payment_method_label((string) $gw) }}</option>
                            @endforeach
                            @unless(in_array('banktransfer', $gateways, true))
                            <option value="banktransfer" {{ old('payment_method', $defaultPaymentMethod ?? '') == 'banktransfer' ? 'selected' : '' }}>{{ __('admin.invoices.bank_transfer') }}</option>
                            @endunless
                            <option value="manual" {{ old('payment_method', $defaultPaymentMethod ?? '') == 'manual' ? 'selected' : '' }}>{{ __('admin.invoices.manual') }}</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="card" style="margin-bottom:15px;">
                <div class="card-header"><strong>{{ __('admin.invoices.summary') }}</strong></div>
                <div class="card-body">
                    <table style="width:100%;font-size:13px;border-collapse:collapse;">
                        <tr>
                            <td style="padding:4px 0;color:#777;">{{ __('admin.invoices.net') }}</td>
                            <td style="padding:4px 0;"></td>
                            <td style="padding:4px 0;text-align:right;font-family:monospace;" x-text="currencyPrefix + subtotal.toFixed(2) + currencySuffix">0.00</td>
                        </tr>
                        <template x-for="g in vatBreakdown" :key="g.label">
                            <tr>
                                <td style="padding:4px 0;color:#777;" x-text="g.label"></td>
                                <td style="padding:4px 0;text-align:right;font-family:monospace;" x-text="currencyPrefix + g.amount.toFixed(2) + currencySuffix">0.00</td>
                                <td style="padding:4px 0;text-align:right;font-family:monospace;" x-text="currencyPrefix + g.net.toFixed(2) + currencySuffix">0.00</td>
                            </tr>
                        </template>
                        <tr style="border-top:2px solid #aaa;background:#f5f5f5;">
                            <td style="padding:6px 0;font-weight:700;">{{ __('admin.invoices.gross') }}</td>
                            <td style="padding:6px 0;"></td>
                            <td style="padding:6px 0;text-align:right;font-weight:700;font-family:monospace;font-size:15px;" x-text="currencyPrefix + grandTotal.toFixed(2) + currencySuffix">0.00</td>
                        </tr>
                    </table>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="width:100%;padding:10px;">{{ __('admin.invoices.create_invoice') }}</button>
        </div>

    </div>
</form>
</div>

<script>
function invoiceBuilder() {
    return {
        items: @json($startWithLine) ? [{ description: '', qty: 1, amount: 0, unit: '', tax_rate: 0, tax_label: '', tax_rule_id: null, show: false, active: -1, dd: null, page: 1 }] : [],
        // The chosen client's services, addons and domains, and which are ticked.
        clientItems: {},
        itemsState: 'idle',
        chosen: @json($selectedItems),
        itemsUrl: @json(route('admin.invoices.client-items', ['client' => '__CLIENT__'])),
        openInvoiceText: @json(__('admin.invoices.on_open_invoice')),
        products: @json($products),
        currencyPrefix: @json($defaultCurrency?->prefix ?? ''),
        currencySuffix: @json($defaultCurrency?->suffix ?? ''),
        taxRate: 0,
        // How the invoice will be taxed when saved: null on top, 'inclusive', 'none' (Invoice::currentTaxMode).
        taxMode: @json(\App\Models\Invoice::currentTaxMode()),
        taxLabel: '',
        clientRates: [],
        // Rates carried by catalog lines, always offered so picking one does
        // not add an option to the select after it has already rendered.
        catalogRates: @json($catalogTaxOptions),
        vatLabel: @json(__('admin.invoices.tax')),
        perPage: 6,
        subtotal: 0,
        taxAmount: 0,
        vatBreakdown: [],
        grandTotal: 0,
        init() {
            const sel = this.$el.querySelector('select[name="client_id"]');
            const opt = sel ? sel.options[sel.selectedIndex] : null;
            if (opt && opt.value) {
                this.clientRates = this.parseRates(opt);
                this.taxLabel = opt.dataset.label || '';
                this.taxRate = this.defaultRate();
            }
            if (this.items.length) {
                this.items[0].tax_rate = this.taxRate;
                this.items[0].tax_label = this.taxLabel;
                this.items[0].tax_rule_id = this.defaultRuleId();
            }
            if (opt && opt.value) { this.loadClientItems(opt.value, true); }
            this.recalculate();
            this.scheduleTaxSelectSync();
        },
        // keep: on the first load, the items ticked on the client page or
        // before a validation error stay ticked; picking another client
        // clears them, since they were someone else's.
        loadClientItems(clientId, keep) {
            if (!keep) { this.chosen = { services: [], addons: [], domains: [] }; }
            this.clientItems = {};
            if (!clientId) { this.itemsState = 'idle'; this.recalculate(); return; }
            this.itemsState = 'loading';
            fetch(this.itemsUrl.replace('__CLIENT__', encodeURIComponent(clientId)), { headers: { 'Accept': 'application/json' } })
                .then(r => { if (!r.ok) { throw new Error(r.status); } return r.json(); })
                .then(data => {
                    this.clientItems = data;
                    // Drop ticks for items that cannot be chosen (gone, or on an open invoice).
                    for (const kind of Object.keys(this.chosen)) {
                        this.chosen[kind] = this.chosen[kind].filter(id => (data[kind] || []).some(it => it.id === id && !it.open_invoice));
                    }
                    this.itemsState = 'ready';
                    this.recalculate();
                })
                .catch(() => { this.itemsState = 'failed'; this.recalculate(); });
        },
        hasClientItems() {
            return Object.values(this.clientItems).some(list => (list || []).length);
        },
        chosenCount() {
            return Object.values(this.chosen).reduce((n, ids) => n + ids.length, 0);
        },
        // Ticked items count towards the summary as the lines they will be,
        // taxed at the client's rate when their product is taxed.
        chosenLines() {
            const lines = [];
            for (const [kind, ids] of Object.entries(this.chosen)) {
                for (const it of (this.clientItems[kind] || [])) {
                    if (ids.includes(it.id)) {
                        lines.push({ qty: 1, amount: it.amount, tax_rate: it.taxed ? this.taxRate : 0, tax_label: it.taxed ? this.taxLabel : '' });
                    }
                }
            }
            return lines;
        },
        setClient(value) {
            const opt = this.$el.querySelector('option[value="' + value + '"]');
            this.clientRates = value && opt ? this.parseRates(opt) : [];
            this.taxLabel = value && opt ? (opt.dataset.label || '') : '';
            this.taxRate = this.defaultRate();
            this.items.forEach(i => { i.tax_rate = this.taxRate; i.tax_label = this.taxLabel; i.tax_rule_id = this.defaultRuleId(); });
            this.loadClientItems(value, false);
            this.recalculate();
            this.setDueDate();
            this.scheduleTaxSelectSync();
        },
        // The due date from the client's payment terms (InvoiceService::defaultDueDate):
        // the invoice date plus the days, moved to the end of that month when asked.
        setDueDate() {
            const sel = this.$el.querySelector('select[name="client_id"]');
            const opt = sel ? sel.options[sel.selectedIndex] : null;
            const date = this.$el.querySelector('input[name="date"]');
            const due = this.$el.querySelector('input[name="due_date"]');
            if (!opt || !opt.value || !date || !date.value || !due) { return; }
            const [y, m, d] = date.value.split('-').map(Number);
            const at = new Date(Date.UTC(y, m - 1, d + parseInt(opt.dataset.dueDays || '0', 10)));
            const end = opt.dataset.dueEom === '1' ? new Date(Date.UTC(at.getUTCFullYear(), at.getUTCMonth() + 1, 0)) : at;
            due.value = end.toISOString().slice(0, 10);
        },
        defaultRate() {
            const d = this.clientRates.find(r => r.is_default);
            return d ? d.rate : (this.clientRates.length ? this.clientRates[0].rate : 0);
        },
        defaultRuleId() {
            const d = this.clientRates.find(r => r.is_default);
            return d ? d.id : (this.clientRates.length ? this.clientRates[0].id : null);
        },
        rateOptions() {
            const seen = new Set();
            const options = [];
            for (const r of [...this.clientRates, ...this.catalogRates]) {
                if (!r || !r.name || seen.has(r.name)) { continue; }
                seen.add(r.name);
                options.push(r);
            }
            return options;
        },
        rateFor(label) {
            return this.rateOptions().find(r => r.name === label) || null;
        },
        // The select is filled by x-for, so on first paint its native value is
        // still the first option (0%) even though the model already holds the
        // rate. Assigning the same model value again does not help: sync the
        // elements once the options exist.
        syncTaxSelects() {
            this.items.forEach((item, index) => {
                const el = document.getElementById('tax-select-' + index);
                if (el) { el.value = item.tax_label || ''; }
            });
        },
        // A row's options are rendered by a nested x-for. Alpine's nextTick can
        // still run before a newly added row has them, and assigning a value
        // to a select without that option leaves it on the first one. Run once
        // after the current flush and again once the render has settled.
        scheduleTaxSelectSync() {
            const sync = () => this.syncTaxSelects();
            setTimeout(sync, 0);
            setTimeout(sync, 150);
        },
        syncItemTax(index) {
            const item = this.items[index];
            const r = this.rateFor(item.tax_label);
            item.tax_rate = r ? r.rate : 0;
            item.tax_rule_id = r ? r.id : null;
            this.recalculate();
        },
        parseRates(opt) {
            try { return JSON.parse(opt.dataset.rates || '[]'); } catch (e) { return []; }
        },
        addItem() {
            this.items.push({ description: '', qty: 1, amount: 0, unit: '', tax_rate: this.taxRate, tax_label: this.taxLabel, tax_rule_id: this.defaultRuleId(), show: false, active: -1, dd: null, page: 1 });
            this.scheduleTaxSelectSync();
        },
        removeItem(index) { if (this.items.length > 1 || this.chosenCount() > 0) { this.items.splice(index, 1); this.recalculate(); this.scheduleTaxSelectSync(); } },
        matchesFor(value) {
            const q = (value || '').trim().toLowerCase();
            return q ? this.products.filter(p => p.name.toLowerCase().includes(q)) : this.products;
        },
        totalPages(item) {
            const n = this.matchesFor(item.description).length;
            return Math.max(1, Math.ceil(n / this.perPage));
        },
        pageList(item) {
            const list = this.matchesFor(item.description);
            const start = (item.page - 1) * this.perPage;
            return list.slice(start, start + this.perPage);
        },
        prevPage(item) { if (item.page > 1) { item.page--; item.active = -1; } },
        nextPage(item) { if (item.page < this.totalPages(item)) { item.page++; item.active = -1; } },
        onTyping(index, value) {
            const item = this.items[index];
            const el = document.getElementById('desc-input-' + index);
            if (el) {
                const r = el.getBoundingClientRect();
                item.dd = { left: r.left, bottom: r.bottom + 4, width: r.width };
            }
            item.show = true;
            item.active = -1;
            item.page = 1;
            if (!this.matchesFor(value).some(p => p.name === value)) {
                this.recalculate();
            }
        },
        move(index, dir) {
            const item = this.items[index];
            const list = this.pageList(item);
            item.show = true;
            if (list.length) {
                item.active = (item.active + dir + list.length) % list.length;
            }
        },
        pickActive(index) {
            const item = this.items[index];
            const list = this.pageList(item);
            const target = item.active >= 0 ? list[item.active] : list[0];
            if (target) { this.select(index, target); }
        },
        select(index, p) {
            const item = this.items[index];
            item.description = p.name;
            item.qty = 1;
            item.amount = p.amount ?? 0;
            item.unit = p.unit || '';
            if (p.tax_rate !== undefined && p.tax_rate !== null) {
                item.tax_rate = p.tax_rate;
                const label = p.tax_label || '';
                const rate = this.rateFor(label);
                item.tax_rule_id = rate ? rate.id : (p.tax_rule_id ?? null);
                item.tax_label = label;
            } else {
                item.tax_rate = p.taxed ? this.taxRate : 0;
                item.tax_label = p.taxed ? this.taxLabel : '';
                item.tax_rule_id = p.taxed ? this.defaultRuleId() : null;
            }
            item.show = false;
            this.recalculate();
            this.scheduleTaxSelectSync();
        },
        lineTotal(item) { return (parseFloat(item.amount) || 0) * (parseInt(item.qty, 10) || 1); },
        fmtRate(r) { return String(Math.round(r * 100) / 100); },
        recalculate() {
            // As the invoice will be saved (Invoice::lineTax): no tax while the shop charges none, and with prices
            // that include tax the VAT is the part of the line it holds.
            const inclusive = this.taxMode === 'inclusive';
            const lines = [...this.items, ...this.chosenLines()];
            const gross = lines.reduce((s, i) => s + this.lineTotal(i), 0);
            const groups = {};
            lines.forEach(i => {
                const rate = this.taxMode === 'none' ? 0 : (parseFloat(i.tax_rate) || 0);
                const label = (i.tax_label || '').trim();
                if (!label && rate <= 0) { return; }
                const key = label || (rate + '%');
                groups[key] = groups[key] || { label: key, rate: rate, amount: 0, net: 0 };
                const share = inclusive ? this.lineTotal(i) * rate / (100 + rate) : this.lineTotal(i) * rate / 100;
                groups[key].amount += share;
                groups[key].net += inclusive ? this.lineTotal(i) - share : this.lineTotal(i);
            });
            this.vatBreakdown = Object.values(groups).map(g => ({
                label: g.label,
                rate: g.rate,
                amount: Math.round(g.amount * 100) / 100,
                net: Math.round(g.net * 100) / 100
            })).sort((a, b) => b.rate - a.rate);
            this.taxAmount = Math.round(this.vatBreakdown.reduce((s, g) => s + g.amount, 0) * 100) / 100;
            this.subtotal = inclusive ? Math.round((gross - this.taxAmount) * 100) / 100 : gross;
            this.grandTotal = Math.round((this.subtotal + this.taxAmount) * 100) / 100;
        }
    };
}
</script>
@endsection
