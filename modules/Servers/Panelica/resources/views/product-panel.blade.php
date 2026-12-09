    <div class="card" data-module-card="panelica" style="margin-bottom:15px;">
        <div class="card-header"><strong>{{ __('admin.products.panelica_resources') }}</strong> <span style="font-size:11px;color:#888;">&mdash; {{ __('admin.products.panelica_resources_hint') }}</span></div>
        <div class="card-body">
            <input type="hidden" name="res_section" value="1">
            <input type="hidden" name="module_product_panel" value="1">
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:12px;">
                <input type="checkbox" name="res_managed" value="1" {{ !empty($cfg['res_managed']) ? 'checked' : '' }}>
                <strong>{{ __('admin.products.managed_mode') }}</strong> &mdash; {{ __('admin.products.managed_mode_hint') }}
            </label>
            <div class="form-group" style="margin-bottom:14px;">
                <label class="form-label" style="font-size:12px;">{{ __('admin.products.existing_plan') }}</label>
                @if(!empty($panelicaPlans))
                <select name="panelica_plan_id" class="form-control" style="font-size:12px;">
                    <option value="">&mdash; {{ __('admin.products.no_plan') }} &mdash;</option>
                    @foreach($panelicaPlans as $pl)
                    <option value="{{ $pl['id'] ?? '' }}" {{ (string)($cfg['panelica_plan_id'] ?? '') === (string)($pl['id'] ?? '') ? 'selected' : '' }}>{{ $pl['name'] ?? ($pl['id'] ?? 'plan') }}</option>
                    @endforeach
                </select>
                @else
                <input type="text" name="panelica_plan_id" value="{{ $cfg['panelica_plan_id'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="d6875821-...">
                @endif
            </div>
            <div class="form-group" style="margin-bottom:14px;">
                <label class="form-label" style="font-size:12px;">{{ __('admin.products.app_hosting') }} &mdash; {{ __('admin.products.app_hosting_hint') }}</label>
                @if(!empty($panelicaTemplates))
                <select name="panelica_app_template" class="form-control" style="font-size:12px;">
                    <option value="">&mdash; {{ __('admin.products.no_app') }} &mdash;</option>
                    @foreach($panelicaTemplates as $tpl)
                    <option value="{{ $tpl['slug'] }}" {{ (string)($cfg['panelica_app_template'] ?? '') === $tpl['slug'] ? 'selected' : '' }}>{{ $tpl['name'] }}</option>
                    @endforeach
                </select>
                @else
                <input type="text" name="panelica_app_template" value="{{ $cfg['panelica_app_template'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="wordpress">
                @endif
                <div style="font-size:11px;color:#888;margin-top:4px;">{{ __('admin.products.app_needs_containers') }}</div>
            </div>
            {{-- Selling ninety-eight apps as ninety-eight products does not
                 scale, so one product can let the customer pick instead. --}}
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:12px;">
                <input type="checkbox" name="panelica_app_choose" value="1" {{ !empty($cfg['panelica_app_choose']) ? 'checked' : '' }}>
                <strong>{{ __('admin.products.customer_picks_app') }}</strong> &mdash; {{ __('admin.products.customer_picks_app_hint') }}
            </label>
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-bottom:12px;">
                <input type="checkbox" name="panelica_container_plan" value="1" {{ !empty($cfg['panelica_container_plan']) ? 'checked' : '' }}>
                <strong>{{ __('admin.products.container_plan') }}</strong> &mdash; {{ __('admin.products.container_plan_hint') }}
            </label>
            @php $numFields = [
                'res_cpu_percent'=>[__('panelica.product.cpu_limit'),100,__('panelica.product.cpu_limit_hint')],'res_memory_mb'=>[__('panelica.product.ram_mb'),1024],
                'res_inode_quota'=>[__('panelica.product.inode_quota'),-1],'res_iops'=>[__('panelica.product.iops'),0],
                'res_io_mbs'=>[__('panelica.product.disk_io'),0],'res_disk_mb'=>[__('panelica.product.disk_mb'),5120],
                'res_bandwidth_mb'=>[__('panelica.product.bandwidth_mb'),51200],'res_process_limit'=>[__('panelica.product.max_processes'),100],
                'res_max_domains'=>[__('panelica.product.max_websites'),1],'res_max_subdomains'=>[__('panelica.product.max_subdomains'),10],
                'res_max_email'=>[__('panelica.product.max_email'),10],'res_max_db'=>[__('panelica.product.max_databases'),5],
                'res_max_ftp'=>[__('panelica.product.max_ftp'),5],'res_max_cron'=>[__('panelica.product.max_cron'),5],
                'res_max_containers'=>[__('panelica.product.max_containers'),0],'res_network_mbit'=>[__('panelica.product.network_mbit'),0],
                'res_php_memory_mb'=>[__('panelica.product.php_memory_mb'),256],'res_php_exec'=>[__('panelica.product.php_exec_s'),30],
                'res_php_upload'=>[__('panelica.product.php_upload_mb'),64],
            ];
            // The panel's defaults are filled in only for a Panelica product. On
            // a product without a module they were saved with every edit nobody
            // made, and the price list then offered "1 GB RAM, 1 vCPU, 5 GB" for
            // a product that has none of it. Left empty, Panelica applies the
            // same defaults itself.
            $resDefaults = strtolower((string) $product->server_type) === 'panelica'; @endphp
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;">
                @foreach($numFields as $k => $meta)
                <div>
                    <label class="form-label" style="font-size:11px;">{{ $meta[0] }}@isset($meta[2]) &mdash; {{ $meta[2] }}@endisset</label>
                    <input type="number" name="{{ $k }}" value="{{ $cfg[$k] ?? ($resDefaults ? $meta[1] : '') }}" placeholder="{{ $meta[1] }}" class="form-control" style="font-size:12px;">
                </div>
                @endforeach
                <div>
                    <label class="form-label" style="font-size:11px;">{{ __('admin.products.ssh_access') }}</label>
                    <select name="res_ssh_level" class="form-control" style="font-size:12px;">
                        @foreach(['none' => __('panelica.product.ssh_none'), 'jailed' => __('panelica.product.ssh_jailed'), 'full' => __('panelica.product.ssh_full')] as $o => $label)<option value="{{ $o }}" {{ ($cfg['res_ssh_level'] ?? 'none')===$o?'selected':'' }}>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" style="font-size:11px;">{{ __('admin.products.quota_mode') }}</label>
                    <select name="res_quota_mode" class="form-control" style="font-size:12px;">
                        @foreach(['strict' => __('panelica.product.quota_strict'), 'monitor' => __('panelica.product.quota_monitor'), 'oversell' => __('panelica.product.quota_oversell')] as $o => $label)<option value="{{ $o }}" {{ ($cfg['res_quota_mode'] ?? 'strict')===$o?'selected':'' }}>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" style="font-size:11px;">ModSecurity</label>
                    <select name="res_modsec" class="form-control" style="font-size:12px;">
                        <option value="on" {{ ($cfg['res_modsec'] ?? 'on')!=='off'?'selected':'' }}>{{ __('admin.products.on') }}</option>
                        <option value="off" {{ ($cfg['res_modsec'] ?? 'on')==='off'?'selected':'' }}>{{ __('admin.products.off') }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" style="font-size:11px;">{{ __('admin.products.backups') }}</label>
                    <select name="res_backup" class="form-control" style="font-size:12px;">
                        <option value="on" {{ ($cfg['res_backup'] ?? 'on')!=='off'?'selected':'' }}>{{ __('admin.products.on') }}</option>
                        <option value="off" {{ ($cfg['res_backup'] ?? 'on')==='off'?'selected':'' }}>{{ __('admin.products.off') }}</option>
                    </select>
                </div>
            </div>
        </div>
    </div>

