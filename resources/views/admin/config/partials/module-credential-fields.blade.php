{{--
    Credential fields stored by the platform (not mapped to a standard server
    column). A blank value keeps the stored secret.

    $descriptor normalised credential descriptor
    $prefix     form bag name, "credentials" by default
--}}
@php
    $prefix = $prefix ?? 'credentials';
    $storeFields = array_values(array_filter($descriptor['fields'] ?? [], static fn (array $field): bool => (bool) ($field['store'] ?? false)));
@endphp

@if($storeFields !== [])
    <div style="grid-column:span 2;margin-top:4px;">
        <label class="form-label" style="font-weight:700;">{{ isset($descriptor['label']) ? __($descriptor['label']) : __('admin.servers.credentials') }}</label>
    </div>
    @foreach($storeFields as $field)
        <div class="form-group">
            <label class="form-label" for="{{ $idPrefix ?? '' }}credential-{{ $field['key'] }}">{{ __($field['label']) }}</label>
            <input type="password"
                   id="{{ $idPrefix ?? '' }}credential-{{ $field['key'] }}"
                   name="{{ $prefix }}[{{ $field['key'] }}]"
                   value=""
                   class="form-control"
                   autocomplete="new-password"
                   placeholder="{{ __('admin.servers.keep_secret') }}">
            @if($field['required'] ?? false)
                <small style="color:#888;">{{ __('admin.servers.credential_required_hint') }}</small>
            @endif
        </div>
    @endforeach
@endif
