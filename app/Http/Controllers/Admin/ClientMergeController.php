<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Services\ClientMergeService;
use Illuminate\Http\Request;

/**
 * Merge a customer's second account into the one they keep (#563): choose the
 * account to keep, see what moves, type the id to confirm.
 */
class ClientMergeController extends Controller
{
    public function __construct(private readonly ClientMergeService $merges) {}

    public function show(Request $request, Client $client)
    {
        abort_unless(ClientMergeService::enabled(), 404);

        $into = null;
        $counts = null;
        $refusal = null;
        if ($request->filled('into')) {
            $into = $this->findClient((string) $request->query('into'));
            if (! $into) {
                $refusal = 'not_found';
            } elseif ($refusal = $this->merges->refusal($client, $into)) {
                $into = $refusal === 'same' ? null : $into;
            } else {
                $counts = $this->merges->preview($client, $into);
            }
        }

        return view('admin.clients.merge', compact('client', 'into', 'counts', 'refusal'));
    }

    public function store(Request $request, Client $client)
    {
        abort_unless(ClientMergeService::enabled(), 404);

        $v = $request->validate([
            'into' => 'required|integer',
            'confirm_id' => 'required|string',
        ]);
        $into = Client::findOrFail($v['into']);

        // The id of the account being emptied, typed by hand.
        if (trim($v['confirm_id']) !== (string) $client->id) {
            return back()->withErrors(['confirm_id' => __('admin.clients.merge_confirm_mismatch')]);
        }
        if ($reason = $this->merges->refusal($client, $into)) {
            return back()->withErrors(['into' => __('admin.clients.merge_refused_'.$reason)]);
        }

        $this->merges->merge($client, $into, auth('admin')->user()->username);

        return redirect()->route('admin.clients.show', $into)
            ->with('success', __('admin.clients.merge_done', ['from' => $client->id, 'into' => $into->id]));
    }

    private function findClient(string $input): ?Client
    {
        $input = trim($input, " #\t");

        return ctype_digit($input) ? Client::find((int) $input) : Client::where('email', $input)->first();
    }
}
