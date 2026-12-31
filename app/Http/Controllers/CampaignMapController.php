<?php

namespace App\Http\Controllers;

use App\Models\FreelanceHire as Hire;
use App\Models\FreelanceHireReport as Report;
use App\Models\MarketerDocument;
use App\Models\User;
use App\Service\ExpertPricing;
use App\Service\HireForm;
use App\Service\HireReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who runs which campaign, for whom and for which product. Admins only. */
class CampaignMapController extends Controller
{
    public function __construct(private readonly HireReports $reports)
    {
    }

    /** GET /admin/freelance/campaigns?marketer_id=&dropshipper_id=&product_id=&status=active|open|closed|all&missing=1 */
    public function index(Request $request): JsonResponse
    {
        $q = Hire::whereNotNull('freelancer_id')->where('skill', 'ad_marketer')
            ->where(fn ($w) => $w->where('mode', '!=', Hire::MODE_ADMIN)->orWhereIn('assign_status', Hire::WITH_EXPERT));
        // What can be chosen, from all campaigns.
        $all = (clone $q)->get(['id', 'freelancer_id', 'dropshipper_id', 'details', 'status']);
        $people = User::whereIn('id', $all->pluck('freelancer_id')->merge($all->pluck('dropshipper_id'))->unique())->get(['id', 'name', 'business_name'])->keyBy('id');
        $choice = fn (string $col) => $all->pluck($col)->unique()->filter()->map(fn ($id) => ['id' => $id, 'name' => $this->name($people->get($id))])->sortBy('name')->values();
        $products = $all->filter(fn (Hire $h) => !empty($h->details['product_id']))->unique(fn (Hire $h) => $h->details['product_id'])
            ->map(fn (Hire $h) => ['id' => (int) $h->details['product_id'], 'name' => $h->details['product_name']])->sortBy('name')->values();

        $status = (string) $request->input('status', 'active');
        match ($status) {
            'active' => $q->where('status', Hire::STATUS_ACTIVE),
            'open' => $q->whereIn('status', Hire::OPEN_STATUSES),
            'closed' => $q->whereNotIn('status', Hire::OPEN_STATUSES),
            default => null,
        };
        foreach (['marketer_id' => 'freelancer_id', 'dropshipper_id' => 'dropshipper_id'] as $input => $col) {
            if ($id = $request->integer($input)) {
                $q->where($col, $id);
            }
        }
        if ($id = $request->integer('product_id')) {
            $q->whereIn('id', $all->filter(fn (Hire $h) => (int) ($h->details['product_id'] ?? 0) === $id)->pluck('id'));
        }
        if ($request->boolean('missing')) {
            $q->whereIn('id', $this->reports->missingIds());
        }
        $page = $q->latest('id')->paginate(max(1, min(100, (int) $request->input('per_page', 30))));
        $states = $this->reports->states($page->getCollection());
        $page->setCollection($page->getCollection()->map(fn (Hire $h) => $this->row($h, $people) + $states[$h->id]));

        return $this->ok(['campaigns' => $page, 'marketers' => $choice('freelancer_id'), 'dropshippers' => $choice('dropshipper_id'), 'products' => $products,
            'active' => $all->where('status', Hire::STATUS_ACTIVE)->count(), 'missing' => count($this->reports->missingIds())]);
    }

    /** GET /admin/marketers/{id}/overview — the head of the marketer's page. */
    public function marketer(int $id): JsonResponse
    {
        $user = User::with('marketerProfile')->where('user_type', 'marketer')->find($id);
        if (!$user) {
            return response()->json(['status' => 'failed', 'message' => 'Marketer not found', 'errors' => null], 404);
        }
        $p = $user->marketerProfile;
        $jobs = Hire::where('freelancer_id', $id)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return $this->ok($user->only(['id', 'name', 'business_name', 'email', 'phone', 'created_at']) + [
            'banned' => (int) $user->banned,
            'application_status' => $p?->application_status ?? 'approved',
            'display_name' => $p?->display_name, 'avatar' => $p?->avatar, 'level' => $p?->level, 'level_source' => $p?->level_source,
            'verified' => $p?->freelance_verified_at !== null, 'mask_identity' => $p?->mask_identity !== false,
            'is_ad_expert' => in_array('ad_marketer', $p?->skills ?? [], true),
            'price' => $p && ExpertPricing::isSet($p) ? ExpertPricing::full($p) : null,
            'badges' => MarketerDocument::badges([$id])[$id] ?? [],
            'counts' => [
                'active' => (int) ($jobs[Hire::STATUS_ACTIVE] ?? 0), 'completed' => (int) ($jobs[Hire::STATUS_COMPLETED] ?? 0),
                'reports_waiting' => Report::where('user_id', $id)->where('status', Report::PENDING)->count(),
                'reports_missing' => count($this->reports->missingIds($id)),
                'documents_waiting' => MarketerDocument::where('user_id', $id)->where('status', MarketerDocument::PENDING)->count(),
            ],
        ]);
    }

    private function row(Hire $h, $people): array
    {
        return $h->only(['id', 'title', 'status', 'created_at']) + [
            'started_at' => $h->accepted_at,
            'marketer' => ['id' => (int) $h->freelancer_id, 'name' => $this->name($people->get($h->freelancer_id))],
            'dropshipper' => ['id' => (int) $h->dropshipper_id, 'name' => $this->name($people->get($h->dropshipper_id))],
            'product' => HireForm::product($h->details, false),
            'product_name' => $h->details['product_name'] ?? null, // when the product is not in our list
            'campaign' => $h->details['campaign'] ?? null, 'platform' => $h->details['platform'] ?? null,
            'daily_budget_usd' => $h->details['daily_budget_usd'] ?? null, 'days' => $h->details['days'] ?? null, 'total_usd' => HireForm::totalUsd($h->details),
        ];
    }

    private function name(?User $u): string
    {
        return $u ? ($u->business_name ?: $u->name) : '—';
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => 'OK', 'data' => $data]);
    }
}
