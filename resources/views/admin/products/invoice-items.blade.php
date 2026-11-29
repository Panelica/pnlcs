@extends('admin.layouts.app')
@section('title', __('admin.products.invoice_items_title'))
@section('content')
@php
$canManage = auth('admin')->user()?->hasPermission('manage_products');
@endphp
@php
$sortUrl = function (string $column) use ($sort, $direction) {
    $params = request()->query();
    unset($params['page']);
    $params['sort'] = $column;
    $params['direction'] = $sort === $column && $direction === 'asc' ? 'desc' : 'asc';
    return route('admin.products.invoice-items', $params);
};
$sortMark = function (string $column) use ($sort, $direction) {
    return $sort === $column ? ($direction === 'asc' ? ' ▲' : ' ▼') : '';
};
@endphp
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <h1><i class="fas fa-file-invoice-dollar"></i> {{ __('admin.products.invoice_items_title') }}</h1>
    @if($canManage)
    <div style="display:flex;gap:6px;flex-wrap:wrap;">
        <button type="button" onclick="openInvoiceItemGroup()" class="btn btn-default btn-sm">+ {{ __('admin.products.new_invoice_item_group') }}</button>
        <button type="button" onclick="openInvoiceItem()" class="btn btn-success btn-sm">+ {{ __('admin.products.add_product_service') }}</button>
    </div>
    @endif
</div>

<div style="padding:8px 0 14px;font-size:12px;color:#777;">{{ __('admin.products.invoice_items_hint') }}</div>

<form method="GET" action="{{ route('admin.products.invoice-items') }}" style="display:flex;align-items:end;gap:10px;flex-wrap:wrap;margin-bottom:15px;">
    <div>
        <label class="form-label" style="font-size:12px;">{{ __('admin.products.filter_by_group') }}</label>
        <select name="group" class="form-control" style="min-width:220px;">
            <option value="">{{ __('admin.products.all_groups') }}</option>
            @foreach($groups as $group)
                <option value="{{ $group->id }}" @selected((string) request('group') === (string) $group->id)>{{ $group->name }}</option>
                @foreach($group->children as $child)
                    <option value="{{ $child->id }}" @selected((string) request('group') === (string) $child->id)>&nbsp;&nbsp;↳ {{ $child->name }}</option>
                @endforeach
            @endforeach
        </select>
    </div>
    <div>
        <label class="form-label" style="font-size:12px;">{{ __('admin.products.items_per_page') }}</label>
        <select name="per_page" class="form-control" style="width:100px;">
            @foreach([25, 50, 100] as $size)
                <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
            @endforeach
        </select>
    </div>
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="direction" value="{{ $direction }}">
    <button type="submit" class="btn btn-default btn-sm">{{ __('admin.products.apply_filters') }}</button>
</form>

@if($canManage)
<div class="card" style="margin-bottom:15px;">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
        <strong>{{ __('admin.products.invoice_item_groups') }}</strong>
        <span style="font-size:12px;color:#777;">{{ $groups->count() }} {{ __('admin.products.invoice_item_groups') }}</span>
    </div>
    @if($groups->isNotEmpty())
    <table class="data-table">
        <thead><tr><th>{{ __('admin.products.invoice_item_group') }}</th><th>{{ __('admin.products.products_services') }}</th><th style="text-align:right;">{{ __('common.table.actions') }}</th></tr></thead>
        <tbody>
        @foreach($groups as $group)
            <tr>
                <td style="font-weight:600;">{{ $group->name }}</td>
                <td>{{ $group->items_count }}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="button" class="btn btn-default btn-xs" onclick='openInvoiceItemGroup({{ json_encode(["id" => $group->id, "name" => $group->name, "parent_id" => null]) }})'>{{ __('common.actions.edit') }}</button>
                    @if($group->children->isEmpty())
                    <form method="POST" action="{{ route('admin.products.invoice-item-groups.destroy', $group) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.products.confirm_delete_invoice_item_group')))">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-danger btn-xs">{{ __('common.actions.delete') }}</button>
                    </form>
                    @else
                    <button type="button" class="btn btn-danger btn-xs" disabled title="{{ __('admin.products.invoice_item_group_has_children') }}">{{ __('common.actions.delete') }}</button>
                    @endif
                </td>
            </tr>
            @foreach($group->children as $child)
            <tr>
                <td style="padding-left:32px;">↳ {{ $child->name }}</td>
                <td>{{ $child->items_count }}</td>
                <td style="text-align:right;white-space:nowrap;">
                    <button type="button" class="btn btn-default btn-xs" onclick='openInvoiceItemGroup({{ json_encode(["id" => $child->id, "name" => $child->name, "parent_id" => $child->parent_id]) }})'>{{ __('common.actions.edit') }}</button>
                    <form method="POST" action="{{ route('admin.products.invoice-item-groups.destroy', $child) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.products.confirm_delete_invoice_item_group')))">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-danger btn-xs">{{ __('common.actions.delete') }}</button>
                    </form>
                </td>
            </tr>
            @endforeach
        @endforeach
        </tbody>
    </table>
    @else
    <div class="card-body" style="color:#999;font-size:13px;">{{ __('admin.products.no_invoice_item_groups') }}</div>
    @endif
</div>
@endif

<div class="card" style="margin-bottom:15px;">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
        <strong>{{ __('admin.products.invoice_items_added') }}</strong>
        <span style="font-size:12px;color:#777;">{{ $invoiceProducts->total() }} {{ __('admin.products.products_services') }}</span>
    </div>
    @if($invoiceProducts->count() > 0)
    <table class="data-table">
        <thead>
            <tr>
                <th><a href="{{ $sortUrl('name') }}" style="color:inherit;text-decoration:none;">{{ __('admin.products.sort_by_name') }}{{ $sortMark('name') }}</a></th>
                <th><a href="{{ $sortUrl('group') }}" style="color:inherit;text-decoration:none;">{{ __('admin.products.sort_by_group') }}{{ $sortMark('group') }}</a></th>
                <th style="text-align:right;"><a href="{{ $sortUrl('price') }}" style="color:inherit;text-decoration:none;">{{ __('admin.invoices.price') }}{{ $sortMark('price') }}</a></th>
                <th>{{ __('admin.products.unit') }}</th>
                <th>{{ __('admin.invoices.tax') }}</th>
                <th style="text-align:right;">{{ __('common.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
        @foreach($invoiceProducts as $p)
        <tr>
            <td style="font-weight:600;">{{ $p->name }}</td>
            <td>
                @if($p->group)
                    @if($p->group->parent){{ $p->group->parent->name }} <span style="color:#aaa;">›</span> @endif
                    {{ $p->group->name }}
                @else
                    <span style="color:#999;">{{ __('admin.products.no_invoice_item_group') }}</span>
                @endif
            </td>
            <td style="text-align:right;font-family:monospace;white-space:nowrap;">{{ money_fmt($p->price) }}</td>
            <td>{{ $p->unit ?: '-' }}</td>
            <td>{{ $p->tax_label ?: rtrim(rtrim(number_format((float) $p->tax_rate, 2), '0'), '.').'%' }}</td>
            <td style="text-align:right;white-space:nowrap;">
                @if($canManage)
                <button type="button" class="btn btn-default btn-xs"
                    onclick='openInvoiceItem({{ json_encode(["id" => $p->id, "name" => $p->name, "price" => $p->price, "unit" => $p->unit, "tax_label" => $p->tax_label, "invoice_item_group_id" => $p->invoice_item_group_id]) }})'>{{ __('common.actions.edit') }}</button>
                <form method="POST" action="{{ route('admin.products.catalog.destroy', $p) }}" style="display:inline;" onsubmit="return pnConfirm(event, @js(__('admin.products.confirm_delete_product_service')))">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-danger btn-xs">{{ __('common.actions.delete') }}</button>
                </form>
                @endif
            </td>
        </tr>
        @endforeach
        </tbody>
    </table>
    @if($invoiceProducts->hasPages())
    <div style="padding:10px 15px;">{{ $invoiceProducts->withQueryString()->links() }}</div>
    @endif
    @else
    <div class="card-body" style="color:#999;font-size:13px;">{{ __('admin.products.no_products_services') }}</div>
    @endif
</div>

@if($canManage)
<div id="modal-invoice-item" style="display:none;position:fixed;inset:0;z-index:1050;align-items:center;justify-content:center;">
    <div style="position:fixed;inset:0;background:rgba(0,0,0,0.5);" onclick="document.getElementById('modal-invoice-item').style.display='none'"></div>
    <div style="position:relative;background:#fff;border-radius:4px;width:460px;max-width:95%;box-shadow:0 5px 30px rgba(0,0,0,0.3);">
        <div style="padding:15px 20px;border-bottom:1px solid #e5e5e5;display:flex;align-items:center;justify-content:space-between;">
            <h4 id="invoice-item-title" style="margin:0;font-size:16px;">{{ __('admin.products.add_product_service') }}</h4>
            <button type="button" onclick="document.getElementById('modal-invoice-item').style.display='none'" style="background:none;border:none;font-size:22px;cursor:pointer;color:#777;">&times;</button>
        </div>
        <form method="POST" id="invoice-item-form" action="{{ route('admin.products.catalog.store') }}">
            @csrf
            <input type="hidden" name="_method" id="ii-method" value="POST">
            <div style="padding:20px;">
                <div class="form-group">
                    <label class="form-label">{{ __('admin.products.product_name') }}</label>
                    <input type="text" name="name" id="ii-name" required class="form-control" placeholder="{{ __('admin.products.invoice_item_name_placeholder') }}">
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.invoices.price') }}</label>
                        <input type="number" name="price" id="ii-price" step="0.01" required class="form-control" placeholder="{{ __('admin.products.invoice_item_price_placeholder') }}">
                    </div>
                    <div class="form-group">
                        <label class="form-label">{{ __('admin.products.unit') }}</label>
                        <input type="text" name="unit" id="ii-unit" class="form-control" placeholder="{{ __('admin.products.invoice_item_unit_placeholder') }}">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.products.invoice_item_group') }}</label>
                    <select name="invoice_item_group_id" id="ii-group" class="form-control">
                        <option value="">{{ __('admin.products.no_invoice_item_group') }}</option>
                        @foreach($groups as $group)
                            <optgroup label="{{ $group->name }}">
                                <option value="{{ $group->id }}">{{ $group->name }}</option>
                                @foreach($group->children as $child)
                                    <option value="{{ $child->id }}">↳ {{ $child->name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.invoices.tax') }}</label>
                    <select name="tax_label" id="ii-tax" class="form-control">
                        <option value="">{{ __('admin.products.zero_tax') }}</option>
                        @foreach($taxRateOptions as $r)
                        <option value="{{ $r->name }}">{{ $r->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div style="padding:12px 20px;border-top:1px solid #e5e5e5;display:flex;gap:8px;justify-content:flex-end;">
                <button type="button" onclick="document.getElementById('modal-invoice-item').style.display='none'" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
                <button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.save_changes') }}</button>
            </div>
        </form>
    </div>
</div>

<div id="modal-invoice-item-group" style="display:none;position:fixed;inset:0;z-index:1050;align-items:center;justify-content:center;">
    <div style="position:fixed;inset:0;background:rgba(0,0,0,0.5);" onclick="document.getElementById('modal-invoice-item-group').style.display='none'"></div>
    <div style="position:relative;background:#fff;border-radius:4px;width:420px;max-width:95%;box-shadow:0 5px 30px rgba(0,0,0,0.3);">
        <div style="padding:15px 20px;border-bottom:1px solid #e5e5e5;display:flex;align-items:center;justify-content:space-between;">
            <h4 id="invoice-item-group-title" style="margin:0;font-size:16px;">{{ __('admin.products.new_invoice_item_group') }}</h4>
            <button type="button" onclick="document.getElementById('modal-invoice-item-group').style.display='none'" style="background:none;border:none;font-size:22px;cursor:pointer;color:#777;">&times;</button>
        </div>
        <form method="POST" id="invoice-item-group-form" action="{{ route('admin.products.invoice-item-groups.store') }}">
            @csrf
            <input type="hidden" name="_method" id="iig-method" value="POST">
            <div style="padding:20px;">
                <div class="form-group">
                    <label class="form-label">{{ __('admin.products.invoice_item_group_name') }}</label>
                    <input type="text" name="name" id="iig-name" required class="form-control" placeholder="{{ __('admin.products.invoice_item_group_name_placeholder') }}">
                </div>
                <div class="form-group">
                    <label class="form-label">{{ __('admin.products.invoice_item_group_type') }}</label>
                    <select name="type" id="iig-type" class="form-control" onchange="syncInvoiceItemGroupParent()">
                        <option value="group">{{ __('admin.products.invoice_item_group_root') }}</option>
                        <option value="subgroup">{{ __('admin.products.invoice_item_subgroup') }}</option>
                    </select>
                </div>
                <div class="form-group" id="iig-parent-wrap" style="display:none;">
                    <label class="form-label">{{ __('admin.products.invoice_item_group_parent') }}</label>
                    <select name="parent_id" id="iig-parent" class="form-control" disabled>
                        <option value="">{{ __('admin.products.invoice_item_group_parent') }}</option>
                        @foreach($groups as $group)
                            <option value="{{ $group->id }}">{{ $group->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div style="padding:12px 20px;border-top:1px solid #e5e5e5;display:flex;gap:8px;justify-content:flex-end;">
                <button type="button" onclick="document.getElementById('modal-invoice-item-group').style.display='none'" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
                <button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.save_changes') }}</button>
            </div>
        </form>
    </div>
</div>

<script>
const defaultInvoiceItemTaxLabel = @json($defaultTaxLabel);
function openInvoiceItem(data) {
    const editing = data && data.id;
    document.getElementById('invoice-item-title').textContent = editing ? '{{ __('common.actions.edit') }}' : '{{ __('admin.products.add_product_service') }}';
    document.getElementById('invoice-item-form').action = editing ? '/admin/products/catalog/' + data.id : '{{ route('admin.products.catalog.store') }}';
    document.getElementById('ii-method').value = editing ? 'PUT' : 'POST';
    document.getElementById('ii-name').value = data?.name || '';
    document.getElementById('ii-price').value = data?.price ?? '';
    document.getElementById('ii-unit').value = data?.unit || '';
    document.getElementById('ii-group').value = data?.invoice_item_group_id || '';
    document.getElementById('ii-tax').value = data?.tax_label || defaultInvoiceItemTaxLabel;
    document.getElementById('modal-invoice-item').style.display = 'flex';
}
function openInvoiceItemGroup(data) {
    const editing = data && data.id;
    document.getElementById('invoice-item-group-title').textContent = editing ? '{{ __('admin.products.edit_invoice_item_group') }}' : '{{ __('admin.products.new_invoice_item_group') }}';
    document.getElementById('invoice-item-group-form').action = editing ? '/admin/products/invoice-item-groups/' + data.id : '{{ route('admin.products.invoice-item-groups.store') }}';
    document.getElementById('iig-method').value = editing ? 'PUT' : 'POST';
    document.getElementById('iig-name').value = data?.name || '';
    document.getElementById('iig-type').value = data?.parent_id ? 'subgroup' : 'group';
    document.getElementById('iig-parent').value = data?.parent_id || '';
    syncInvoiceItemGroupParent();
    document.getElementById('modal-invoice-item-group').style.display = 'flex';
}
function syncInvoiceItemGroupParent() {
    const subgroup = document.getElementById('iig-type').value === 'subgroup';
    document.getElementById('iig-parent-wrap').style.display = subgroup ? 'block' : 'none';
    document.getElementById('iig-parent').disabled = !subgroup;
}
</script>
@endif
@endsection
