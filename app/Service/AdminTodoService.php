<?php

namespace App\Service;

use App\Models\DocumentKyc;
use App\Models\EcommerceWebsiteLead;
use App\Models\FreelanceHire;
use App\Models\FreelanceHireReport;
use App\Models\MarketerDocument;
use App\Models\Lead;
use App\Models\MarketerProof;
use App\Models\MarketerService;
use App\Models\NursingCase;
use App\Models\Order;
use App\Models\PartnerProductRequirement;
use App\Models\PayoutFlag;
use App\Models\Product;
use App\Models\ProductCampaignDropshipper;
use App\Models\ProductStockRequirement;
use App\Models\SettlementInvoice;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WalletTopup;
use App\Models\WithdrawRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin dashboard → "today's tasks": everything that waits for the team right now.
 *
 * Nothing is stored: each line counts the open records themselves, so a task leaves the list when the work is done.
 * To add a task: one line in tasks() here, and its text and link in the website's TodayTasks.jsx.
 */
class AdminTodoService
{
    /** Older products that were never approved are not today's work. */
    private const NEW_PRODUCT_DAYS = 30;
    private const LOGIN_HELP_DAYS = 30;

    public function __construct(private LoginHelpService $loginHelp) {}

    /**
     * Most important first; only lines with something to do.
     *
     * @param  bool  $accounts  admins see money and accounts too, product managers do not
     * @return array{tasks: array<int, array>, total: int, late: int}
     */
    public function list(bool $accounts): array
    {
        $tasks = [];
        foreach ($this->tasks($accounts) as $key => [$accountsOnly, $count]) {
            if ($accountsOnly && !$accounts) {
                continue;
            }
            try {
                $row = $count();
            } catch (\Throwable $e) {
                report($e); // one broken count must not hide the rest

                continue;
            }
            if ($row['count'] > 0) {
                $tasks[] = ['key' => $key] + $row;
            }
        }

        return [
            'tasks' => $tasks,
            'total' => array_sum(array_column($tasks, 'count')),
            'late' => array_sum(array_column($tasks, 'late')),
        ];
    }

    /** key => [accounts admins only, counter], in order of importance. */
    private function tasks(bool $accounts): array
    {
        return [
            'orders' => [false, fn () => $this->waiting(Order::where('status', Order::STATUS_PENDING), 24)],
            'withdraws' => [true, fn () => $this->waiting(WithdrawRequest::whereIn('status', ['pending', 'approved']), 24, amount: true)],
            'topups' => [true, fn () => $this->waiting(WalletTopup::where('status', 'pending'), 6, amount: true)],
            'support_tickets' => [false, fn () => $this->waiting(SupportTicket::whereIn(DB::raw('LOWER(status)'), ['open', 'in progress']), 24)],
            'whatsapp' => [false, fn () => $this->waiting(WaConversation::where('status', 'open')->where('unread_count', '>', 0)
                ->where('contact_type', '!=', 'team'), 12, 'last_inbound_at')],
            'login_help' => [true, fn () => $this->loginHelp()],
            'sourcing' => [false, fn () => $this->sourcing()],
            'products' => [false, fn () => $this->waiting(Product::where('approved', 0)
                ->where('created_at', '>=', now()->subDays(self::NEW_PRODUCT_DAYS)), 48)],
            'new_dropshippers' => [true, fn () => $this->waiting($this->signUps('dropshipper'), 24)],
            'new_vendors' => [true, fn () => $this->waiting($this->signUps('vendor'), 24)],
            'new_marketers' => [true, fn () => $this->waiting(User::where('user_type', 'marketer')->whereNull('account_closed_at')
                ->whereHas('marketerProfile', fn ($q) => $q->where('application_status', 'pending')), 24)],
            'kyc' => [true, fn () => $this->kyc()],
            'hires' => [false, fn () => $this->waiting(FreelanceHire::query()->toAssign(), 24)],
            'hire_next' => [false, fn () => $this->waiting(FreelanceHire::whereIn('id', app(HireProgress::class)->waitingForAdmin($accounts, ['start', 'quiet', 'budget_used', 'finish'])), 24, 'updated_at')],
            'hire_money' => [true, fn () => $this->waiting(app(HireProgress::class)->moneyWork(FreelanceHire::query()), 24, 'updated_at')],
            'expert_proofs' => [true, fn () => $this->proofs()],
            'marketer_documents' => [true, fn () => $this->waiting(MarketerDocument::where('status', MarketerDocument::PENDING), 48, 'updated_at')],
            'ad_reports' => [false, fn () => $this->waiting(FreelanceHireReport::where('status', FreelanceHireReport::PENDING), 24)],
            'ad_reports_missing' => [false, fn () => ['count' => $n = count(app(HireReports::class)->missingIds()), 'late' => $n, 'oldest_at' => null]],
            'campaign_help' => [false, fn () => $this->campaignHelp()],
            'vendor_invoices' => [true, fn () => $this->waiting(SettlementInvoice::where('type', SettlementInvoice::TYPE_VENDOR_SETTLEMENT)
                ->where('status', SettlementInvoice::STATUS_PAID), 24, 'paid_at')],
            'payout_flags' => [true, fn () => $this->waiting(PayoutFlag::where('status', PayoutFlag::STATUS_OPEN), 72)],
            'lead_calls' => [false, fn () => $this->leadCalls()],
            'care_review' => [false, fn () => $this->waiting(NursingCase::where('stage', NursingCase::STAGE_REVIEW), 48, 'stage_changed_at')],
            'stock_needed' => [false, fn () => $this->stockNeeded()],
            'ecommerce_leads' => [false, fn () => $this->waiting(EcommerceWebsiteLead::where('status', EcommerceWebsiteLead::STATUS_NEW), 48)],
        ];
    }

    /** How many wait, how many wait longer than $hours, and since when the first one waits. */
    private function waiting($query, int $hours, string $since = 'created_at', bool $amount = false): array
    {
        $row = [
            'count' => (clone $query)->count(),
            'late' => (clone $query)->where($since, '<', now()->subHours($hours))->count(),
            'oldest_at' => $this->iso((clone $query)->min($since)),
        ];

        return $amount ? $row + ['amount' => round((float) $query->sum('amount'), 2)] : $row;
    }

    private function signUps(string $type)
    {
        return User::where('user_type', $type)->where('awaiting_approval', true)->where('banned', 1)->whereNull('account_closed_at');
    }

    /** Wrong password, still not signed in and nobody wrote to them yet (Support → Login Help). */
    private function loginHelp(): array
    {
        $rows = $this->loginHelp->waiting(self::LOGIN_HELP_DAYS)->whereNull('messaged_at');

        return [
            'count' => $rows->count(),
            'late' => $rows->filter(fn ($r) => Carbon::parse($r['last_failed_at'])->lt(now()->subDay()))->count(),
            'oldest_at' => $rows->min('last_failed_at'),
        ];
    }

    /** Product requests of dropshippers and marketers; late = their own deadline has passed. */
    private function sourcing(): array
    {
        $open = PartnerProductRequirement::whereIn('status', PartnerProductRequirement::OPEN_STATUSES);

        return [
            'count' => (clone $open)->count(),
            'late' => (clone $open)->where('deadline_at', '<', now())->count(),
            'oldest_at' => $this->iso((clone $open)->min('created_at')),
        ];
    }

    /** People, not papers: one person sends several documents. */
    private function kyc(): array
    {
        $sent = DocumentKyc::where('status', 'submitted');

        return [
            'count' => (clone $sent)->distinct()->count('user_id'),
            'late' => (clone $sent)->where('updated_at', '<', now()->subHours(48))->distinct()->count('user_id'),
            'oldest_at' => $this->iso((clone $sent)->min('updated_at')),
        ];
    }

    /** Ad experts' screenshots and service pictures that dropshippers can not see until they are checked. */
    private function proofs(): array
    {
        $a = $this->waiting(MarketerProof::where('status', MarketerProof::PENDING), 48);
        $b = $this->waiting(MarketerService::where('status', MarketerService::STATUS_ACTIVE)->where('images_status', 'pending'), 48, 'updated_at');

        return [
            'count' => $a['count'] + $b['count'],
            'late' => $a['late'] + $b['late'],
            'oldest_at' => collect([$a['oldest_at'], $b['oldest_at']])->filter()->min(),
        ];
    }

    /** Campaign dropshippers who pressed "I need help". With one product the page can link straight to it. */
    private function campaignHelp(): array
    {
        $help = ProductCampaignDropshipper::where('answer', 'help')->where('status', '!=', 'stopped');
        $products = (clone $help)->distinct()->pluck('product_id');

        return $this->waiting($help, 24, 'answered_at') + ['product_id' => $products->count() === 1 ? (int) $products->first() : null];
    }

    /** Calls planned for today or earlier (same rule as Lead Manager → today). Late = planned for a day before today. */
    private function leadCalls(): array
    {
        $today = Carbon::now('Asia/Dhaka')->startOfDay();
        $due = Lead::whereNotIn('status', ['converted', 'cancelled'])->whereNotNull('next_call_at')
            ->where('next_call_at', '<=', $today->copy()->endOfDay()->utc());

        return [
            'count' => (clone $due)->count(),
            'late' => (clone $due)->where('next_call_at', '<', $today->copy()->utc())->count(),
            'oldest_at' => null,
        ];
    }

    /** Stock the team promised to bring for a product, needed within 3 days and still not there. */
    private function stockNeeded(): array
    {
        $today = Carbon::now('Asia/Dhaka');
        $rows = ProductStockRequirement::where('product_stock_requirements.status', ProductStockRequirement::STATUS_OPEN)
            ->join('products', 'products.id', '=', 'product_stock_requirements.product_id')
            ->whereRaw('COALESCE(products.current_stock, 0) < product_stock_requirements.target_qty')
            ->whereDate('needed_by', '<=', $today->copy()->addDays(3)->toDateString());
        $products = (clone $rows)->distinct()->pluck('product_id');

        return [
            'count' => (clone $rows)->count(),
            'late' => (clone $rows)->whereDate('needed_by', '<', $today->toDateString())->count(),
            'oldest_at' => null,
            'product_id' => $products->count() === 1 ? (int) $products->first() : null,
        ];
    }

    private function iso($value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }
}
