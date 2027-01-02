{{--
    The discount of a client group on single product groups, in place of its
    general discount. $group is null in the "add" form. An empty field leaves
    the general discount; zero keeps that product group at full price.
--}}
@if($productGroups->isNotEmpty())
<div class="form-group">
    <label class="form-label">{{ __('admin.client_groups.product_group_discounts') }}</label>
    <div style="font-size:12px;color:#888;margin-bottom:6px;">{{ __('admin.client_groups.product_group_discounts_hint') }}</div>
    <div style="max-height:180px;overflow-y:auto;">
        @foreach($productGroups as $productGroup)
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;">
            <span style="font-size:13px;">{{ $productGroup->name }}</span>
            <input type="number" name="product_group_discounts[{{ $productGroup->id }}]" min="0" max="100" step="0.01" class="form-control" style="width:90px;"
                aria-label="{{ $productGroup->name }}"
                value="{{ $group?->productGroupDiscounts->firstWhere('product_group_id', $productGroup->id)?->discount_percent }}">
        </div>
        @endforeach
    </div>
</div>
@endif
