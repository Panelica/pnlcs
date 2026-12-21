<?php

namespace Modules\Reports\AffiliateTree\Http\Admin;

use App\Http\Controllers\Controller;
use App\Models\Affiliate;
use App\Models\Client;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\View\View;

class AffiliateTreeController extends Controller
{
    public function index(): View
    {
        $affiliates = Affiliate::with('client')->orderBy('balance', 'desc')->get();

        // Build the referral tree: for each affiliate, find clients they referred,
        // then recurse if those clients are themselves affiliates.
        $tree = $this->buildTree($affiliates);

        $totalAffiliates = $affiliates->count();
        $totalReferred = Client::whereNotNull('affiliate_id')->count();

        ViewFacade::addNamespace('affiliatetree', __DIR__.'/../../resources/views');

        return view('affiliatetree::index', compact('tree', 'totalAffiliates', 'totalReferred'));
    }

    private function buildTree(\Illuminate\Database\Eloquent\Collection $affiliates): array
    {
        $byId = $affiliates->keyBy('id');
        $roots = [];

        foreach ($affiliates as $affiliate) {
            $client = $affiliate->client;
            if (! $client) {
                continue;
            }

            // Clients referred by this affiliate's client? No - clients are referred
            // by an affiliate, not by a client. Find clients where affiliate_id = this affiliate's id.
            $referred = Client::where('affiliate_id', $affiliate->id)
                ->with('affiliate')
                ->get();

            $children = [];
            foreach ($referred as $referredClient) {
                $childNode = [
                    'client' => $referredClient,
                    'children' => [],
                ];

                // If the referred client is also an affiliate, recurse
                $childAffiliate = $byId->get($referredClient->id);
                if ($childAffiliate) {
                    $childNode['children'] = $this->buildChildren($childAffiliate, $byId, []);
                }

                $children[] = $childNode;
            }

            $roots[] = [
                'affiliate' => $affiliate,
                'client' => $client,
                'children' => $children,
            ];
        }

        return $roots;
    }

    private function buildChildren(Affiliate $affiliate, \Illuminate\Database\Eloquent\Collection $byId, array $visited): array
    {
        if (in_array($affiliate->id, $visited)) {
            return [];
        }
        $visited[] = $affiliate->id;

        $children = [];
        $referred = Client::where('affiliate_id', $affiliate->id)->get();

        foreach ($referred as $referredClient) {
            $childNode = [
                'client' => $referredClient,
                'children' => [],
            ];

            $childAffiliate = $byId->get($referredClient->id);
            if ($childAffiliate) {
                $childNode['children'] = $this->buildChildren($childAffiliate, $byId, $visited);
            }

            $children[] = $childNode;
        }

        return $children;
    }
}
