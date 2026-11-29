<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AddonExecutionStatus;
use App\Http\Controllers\Controller;
use App\Models\ServiceAddonExecution;
use App\Services\Addons\AddonExecutionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AddonExecutionController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_column(AddonExecutionStatus::cases(), 'value'))],
            'module' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $query = ServiceAddonExecution::query()
            ->with(['serviceAddon.addon', 'service', 'client'])
            ->withCount(['attemptHistory as attempts_count'])
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['module'])) {
            $query->where('module', $filters['module']);
        }

        if ($term = trim((string) ($filters['q'] ?? ''))) {
            $query->where(function ($search) use ($term): void {
                $search->whereHas('serviceAddon.addon', fn ($addon) => $addon->where('name', 'like', '%'.$term.'%'))
                    ->orWhereHas('service', fn ($service) => $service->where('domain', 'like', '%'.$term.'%'))
                    ->orWhereHas('client', fn ($client) => $client
                        ->where('company_name', 'like', '%'.$term.'%')
                        ->orWhere('first_name', 'like', '%'.$term.'%')
                        ->orWhere('last_name', 'like', '%'.$term.'%')
                        ->orWhere('email', 'like', '%'.$term.'%'));
            });
        }

        return view('admin.config.addon-executions', [
            'executions' => $query->paginate(25)->withQueryString(),
            'filters' => $filters,
            'statuses' => AddonExecutionStatus::cases(),
            'modules' => ServiceAddonExecution::whereNotNull('module')
                ->distinct()
                ->orderBy('module')
                ->pluck('module'),
        ]);
    }

    public function show(ServiceAddonExecution $execution): View
    {
        $execution->load([
            'serviceAddon.addon',
            'service',
            'client',
            'sourceInvoice',
            'attemptHistory',
        ]);

        return view('admin.config.addon-execution', compact('execution'));
    }

    public function retry(ServiceAddonExecution $execution, AddonExecutionService $service): RedirectResponse
    {
        if (! $service->retry($execution)) {
            return back()->with('error', __('admin.addons.execution_retry_refused'));
        }

        return back()->with('success', __('admin.addons.execution_retried'));
    }
}
