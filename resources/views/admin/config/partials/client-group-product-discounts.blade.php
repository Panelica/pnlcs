{{--
    The discount of a client group on single product groups, in place of its
    general discount. $group is null in the "add" form. An empty field leaves
    the general discount; zero keeps that product group at full price. With a
    basis other than "fixed" and its steps the discount grows by volume.
--}}
@if($productGroups->isNotEmpty())
<div class="form-group">
    <label class="form-label">{{ __('admin.client_groups.product_group_discounts') }}</label>
    <div style="font-size:12px;color:#888;margin-bottom:6px;">{{ __('admin.client_groups.product_group_discounts_hint') }}</div>
    <div style="font-size:12px;color:#888;margin-bottom:6px;">{{ __('admin.client_groups.tiers_hint') }}</div>
    <div style="max-height:220px;overflow-y:auto;">
        @foreach($productGroups as $productGroup)
        @php
            $own = $group?->productGroupDiscounts->firstWhere('product_group_id', $productGroup->id);
            $steps = $own?->tiers->map(fn ($tier) => (float) $tier->threshold.'='.(float) $tier->discount_percent)->implode(', ');
        @endphp
        <div style="margin-bottom:8px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;">
                <span style="font-size:13px;">{{ $productGroup->name }}</span>
                <input type="number" name="product_group_discounts[{{ $productGroup->id }}]" min="0" max="100" step="0.01" class="form-control" style="width:90px;"
                    aria-label="{{ $productGroup->name }}"
                    value="{{ $own?->discount_percent }}">
            </div>
            <div style="display:flex;align-items:center;gap:8px;">
                <select name="product_group_basis[{{ $productGroup->id }}]" class="form-control" style="flex:1;" aria-label="{{ $productGroup->name }}: {{ __('admin.client_groups.basis') }}">
                    @foreach(\App\Models\ClientGroupDiscount::BASES as $basis)
                    <option value="{{ $basis }}" @selected(($own?->basis ?? 'fixed') === $basis)>{{ __('admin.client_groups.basis_'.$basis) }}</option>
                    @endforeach
                </select>
                <input type="text" name="product_group_tiers[{{ $productGroup->id }}]" class="form-control" style="flex:1;" maxlength="500"
                    aria-label="{{ $productGroup->name }}: {{ __('admin.client_groups.tiers') }}"
                    placeholder="10=20, 20=30" value="{{ $steps }}">
            </div>
        </div>
        @endforeach
    </div>
</div>
@endif
