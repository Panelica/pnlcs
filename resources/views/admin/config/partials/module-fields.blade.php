{{--
    Generic module configuration fields.

    $fields   normalised schema fields (App\Support\Module\ModuleConfigSchema)
    $values   current values (array)
    $prefix   form bag name, "settings" by default
    $idPrefix optional id prefix for the edit form
--}}
@php
    $prefix = $prefix ?? 'settings';
    $idPrefix = $idPrefix ?? '';
    $values = is_array($values ?? null) ? $values : [];
@endphp

<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
    @foreach($fields as $field)
        @php
            $name = (string) $field['name'];
            $value = array_key_exists($name, $values) ? $values[$name] : data_get($values, $name, $field['default'] ?? null);
            $inputName = $prefix.'['.$name.']';
            $id = $idPrefix.'module-'.str_replace(['.', '[', ']'], '-', $name);
            $isSecret = (bool) ($field['secret'] ?? false);
            $wide = in_array($field['type'], ['textarea', 'multiselect'], true) || $field['description'] !== '';
        @endphp
        <div class="form-group" data-module-field="{{ $name }}" style="{{ $wide ? 'grid-column:span 2;' : '' }}">
            <label class="form-label" for="{{ $id }}">{{ __($field['label']) }}</label>

            @switch($field['type'])
                @case('textarea')
                    <textarea id="{{ $id }}" name="{{ $inputName }}" rows="3" class="form-control" @if($field['read_only']) readonly @endif>{{ $value }}</textarea>
                    @break

                @case('bool')
                @case('boolean')
                    <label style="font-size:13px;display:flex;align-items:center;gap:6px;cursor:pointer;">
                        <input type="checkbox" id="{{ $id }}" name="{{ $inputName }}" value="1" @checked((bool) $value) @if($field['read_only']) disabled @endif>
                        {{ __($field['label']) }}
                    </label>
                    @break

                @case('select')
                    <select id="{{ $id }}" name="{{ $inputName }}" class="form-control" @if($field['read_only']) disabled @endif>
                        @foreach($field['options'] as $optionValue => $optionLabel)
                            <option value="{{ $optionValue }}" @selected((string) $value === (string) $optionValue)>{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                    @break

                @case('multiselect')
                    <select id="{{ $id }}" name="{{ $inputName }}[]" class="form-control" multiple @if($field['read_only']) disabled @endif>
                        @foreach($field['options'] as $optionValue => $optionLabel)
                            <option value="{{ $optionValue }}" @selected(in_array((string) $optionValue, array_map('strval', (array) $value), true))>{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                    @break

                @case('int')
                @case('integer')
                @case('bytes')
                    <input type="number" id="{{ $id }}" name="{{ $inputName }}" value="{{ $value }}" class="form-control" step="1" @if($field['type'] === 'bytes') min="0" @endif @if($field['read_only']) readonly @endif>
                    @break

                @case('password')
                @case('secret')
                    <input type="password" id="{{ $id }}" name="{{ $inputName }}" value="" class="form-control" autocomplete="new-password" placeholder="{{ __('admin.servers.keep_secret') }}" @if($field['read_only']) readonly @endif>
                    @break

                @case('url')
                    <input type="url" id="{{ $id }}" name="{{ $inputName }}" value="{{ $value }}" class="form-control" @if($field['read_only']) readonly @endif>
                    @break

                @case('email')
                    <input type="email" id="{{ $id }}" name="{{ $inputName }}" value="{{ $value }}" class="form-control" @if($field['read_only']) readonly @endif>
                    @break

                @case('date')
                    <input type="date" id="{{ $id }}" name="{{ $inputName }}" value="{{ $value }}" class="form-control" @if($field['read_only']) readonly @endif>
                    @break

                @default
                    <input type="text" id="{{ $id }}" name="{{ $inputName }}" value="{{ $value }}" class="form-control" placeholder="{{ $field['placeholder'] }}" @if($field['read_only']) readonly @endif>
            @endswitch

            @if($field['description'] !== '')
                <small style="color:#888;">{{ __($field['description']) }}</small>
            @endif
        </div>
    @endforeach
</div>
