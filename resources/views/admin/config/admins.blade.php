@extends('admin.layouts.app')
@section('title', __('admin.admins.title'))
@section('content')
<div class="page-header">
    <div>
        <h1>{{ __('admin.admins.title') }}</h1>
        <div style="font-size:13px;color:#777;">{{ __('admin.admins.description') }}</div>
    </div>
    <button type="button" onclick="openModal('add-admin')" class="btn btn-primary btn-sm">+ {{ __('admin.admins.add_admin') }}</button>
</div>

@if($admins->isEmpty())
<div class="card"><div class="card-body" style="text-align:center;color:#999;padding:40px;">{{ __('admin.admins.no_admins') }}</div></div>
@else
<div class="card">
    <table class="data-table">
        <thead><tr><th>{{ __('common.table.name') }}</th><th>{{ __('admin.admins.username_email') }}</th><th>{{ __('common.table.role') }}</th><th>{{ __('common.table.last_login') }}</th><th>{{ __('common.table.status') }}</th><th style="text-align:right;">{{ __('common.table.actions') }}</th></tr></thead>
        <tbody>
            @foreach($admins as $admin)
            <tr>
                <td>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <div style="width:32px;height:32px;border-radius:50%;background:#e8eef7;display:flex;align-items:center;justify-content:center;color:#337ab7;font-weight:700;font-size:11px;flex-shrink:0;">
                            {{ initial($admin->first_name) }}{{ initial($admin->last_name) }}
                        </div>
                        <span style="font-weight:600;">{{ $admin->full_name }}</span>
                    </div>
                </td>
                <td>
                    <div style="font-size:13px;">{{ $admin->username }}</div>
                    <div style="font-size:12px;color:#777;">{{ $admin->email }}</div>
                </td>
                <td>
                    {{ $admin->role?->name ?? '—' }}
                    @if($admin->role?->is_full_admin)<span style="margin-left:4px;background:#fcf8e3;color:#8a6d3b;font-size:11px;padding:1px 6px;border-radius:3px;">{{ __('admin.admins.full_access') }}</span>@endif
                </td>
                <td style="font-size:12px;color:#777;">{{ $admin->last_login ? $admin->last_login->diffForHumans() : __('admin.admins.never') }}</td>
                <td>
                    @if($admin->is_disabled)<span class="badge-suspended">{{ __('admin.admins.disabled') }}</span>
                    @else<span class="badge-active">{{ __('admin.admins.active') }}</span>@endif
                </td>
                <td style="text-align:right;">
                    <div style="display:flex;gap:6px;justify-content:flex-end;">
                        <button type="button" onclick="openModal('edit-admin-{{ $admin->id }}')" class="btn btn-default btn-xs">{{ __('common.actions.edit') }}</button>
                        @if($admin->id !== auth('admin')->id())
                        <form method="POST" action="{{ route('admin.config.admins.destroy', $admin) }}" onsubmit="return pnConfirm(event, @js($admin->full_name), {title: @js(__('admin.admins.confirm_delete')), danger: true})" style="display:inline;">
                            @csrf @method('DELETE')<button type="submit" class="btn btn-danger btn-xs">{{ __('common.actions.delete') }}</button>
                        </form>
                        @endif
                    </div>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

@foreach($admins as $admin)
<x-modal :name="'edit-admin-' . $admin->id" title="{{ __('admin.admins.edit_admin') }}" maxWidth="lg">
    <form method="POST" action="{{ route('admin.config.admins.update', $admin) }}">
        @csrf @method('PUT')
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 15px;">
            <div class="form-group"><label class="form-label">{{ __('common.form.first_name') }}</label><input type="text" name="first_name" value="{{ $admin->first_name }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.last_name') }}</label><input type="text" name="last_name" value="{{ $admin->last_name }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.username') }}</label><input type="text" name="username" value="{{ $admin->username }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.email') }}</label><input type="email" name="email" value="{{ $admin->email }}" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('admin.admins.role') }}</label>
                <select name="role_id" required class="form-control">
                    @foreach($roles as $role)<option value="{{ $role->id }}" @selected($admin->role_id===$role->id)>{{ $role->name }}</option>@endforeach
                </select>
            </div>
            <div class="form-group"><label class="form-label">{{ __('common.form.new_password') }}<span style="color:#999;font-weight:400;">({{ __('admin.admins.leave_blank_to_keep') }})</span></label><input type="password" name="password" minlength="6" class="form-control"></div>
        </div>
        <input type="hidden" name="notification_settings" value="1">
        <div class="form-group">
            <label class="form-label">{{ __('admin.admins.support_departments') }}</label>
            <div style="display:flex;flex-wrap:wrap;gap:6px 16px;">
                @forelse($departments as $department)
                <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="support_departments[]" value="{{ $department->id }}" @checked($admin->handlesDepartment($department->id))> {{ $department->name }}</label>
                @empty
                <span style="font-size:12px;color:#777;">{{ __('admin.admins.no_departments') }}</span>
                @endforelse
            </div>
        </div>
        <div class="form-group">
            <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="ticket_notifications" value="1" @checked($admin->ticket_notifications)> {{ __('admin.admins.ticket_notifications') }}</label>
            <div style="font-size:12px;color:#777;">{{ __('admin.admins.ticket_notifications_help') }}</div>
        </div>
        <div class="form-group">
            <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="ticket_reply_notifications" value="1" @checked($admin->preferences['ticket_reply_notifications'] ?? false)> {{ __('admin.admins.ticket_reply_notifications') }}</label>
            <div style="font-size:12px;color:#777;">{{ __('admin.admins.ticket_reply_notifications_help') }}</div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
            <button type="button" onclick="closeModal('edit-admin-{{ $admin->id }}')" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('common.actions.save_changes') }}</button>
        </div>
    </form>
</x-modal>
@endforeach

<x-modal name="add-admin" title="{{ __('admin.admins.add_new_admin') }}" maxWidth="lg">
    <form method="POST" action="{{ route('admin.config.admins.store') }}">
        @csrf
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 15px;">
            <div class="form-group"><label class="form-label">{{ __('common.form.first_name') }}</label><input type="text" name="first_name" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.last_name') }}</label><input type="text" name="last_name" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.username') }}</label><input type="text" name="username" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.email') }}</label><input type="email" name="email" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('common.form.password') }}</label><input type="password" name="password" minlength="6" required class="form-control"></div>
            <div class="form-group"><label class="form-label">{{ __('admin.admins.role') }}</label>
                <select name="role_id" required class="form-control">
                    <option value="">-- {{ __('admin.admins.select_role') }} --</option>
                    @foreach($roles as $role)<option value="{{ $role->id }}">{{ $role->name }}</option>@endforeach
                </select>
            </div>
        </div>
        <input type="hidden" name="notification_settings" value="1">
        <div class="form-group">
            <label class="form-label">{{ __('admin.admins.support_departments') }}</label>
            <div style="display:flex;flex-wrap:wrap;gap:6px 16px;">
                @forelse($departments as $department)
                <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="support_departments[]" value="{{ $department->id }}" @checked(false)> {{ $department->name }}</label>
                @empty
                <span style="font-size:12px;color:#777;">{{ __('admin.admins.no_departments') }}</span>
                @endforelse
            </div>
        </div>
        <div class="form-group">
            <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="ticket_notifications" value="1" @checked(true)> {{ __('admin.admins.ticket_notifications') }}</label>
            <div style="font-size:12px;color:#777;">{{ __('admin.admins.ticket_notifications_help') }}</div>
        </div>
        <div class="form-group">
            <label style="font-weight:400;display:flex;align-items:center;gap:6px;"><input type="checkbox" name="ticket_reply_notifications" value="1"> {{ __('admin.admins.ticket_reply_notifications') }}</label>
            <div style="font-size:12px;color:#777;">{{ __('admin.admins.ticket_reply_notifications_help') }}</div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px;">
            <button type="button" onclick="closeModal('add-admin')" class="btn btn-default btn-sm">{{ __('common.actions.cancel') }}</button>
            <button type="submit" class="btn btn-primary btn-sm">{{ __('admin.admins.create_admin') }}</button>
        </div>
    </form>
</x-modal>
@endsection
