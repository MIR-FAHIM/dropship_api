<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Models\UserEditLog;
use App\Models\RegistrationErrorLog;
use App\Models\ResellerTransaction;
use App\Service\RecordAccess;
use App\Jobs\SendWhatsAppActivationJob;
use App\Service\ApiTokenService;
use App\Service\MuthobartaSmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    private function maskSensitive(array $payload): array
    {
        unset($payload['password'], $payload['password_confirmation']);
        return $payload;
    }

    private function resolveUserForRegistrationLog(Request $request): ?User
    {
        $email = $request->input('email');

        if (!empty($email)) {
            return User::where('email', $email)->first();
        }

        return null;
    }

    private function storeRegistrationError(Request $request, string $message, ?User $user = null, string $level = 'error', ?\Throwable $exception = null): void
    {
        try {
            $logMessage = $message;
            if ($exception instanceof \Illuminate\Validation\ValidationException) {
                $logMessage .= ' | Errors: ' . json_encode($exception->errors(), JSON_UNESCAPED_UNICODE);
            } elseif ($exception) {
                $logMessage .= ' | ' . $exception->getMessage();
            }

            RegistrationErrorLog::create([
                'user_id' => $user?->id,
                'level' => $level,
                'message' => $logMessage,
                'file' => $exception?->getFile(),
                'line' => $exception?->getLine(),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_data' => json_encode($this->maskSensitive($request->all()), JSON_UNESCAPED_UNICODE),
                'stack_trace' => $exception?->getTraceAsString(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Avoid breaking registration flow if logging fails.
        }
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    /**
     * POST /users/dropshipper-register
     */
    public function dropshipperRegister(Request $request)
    {
        try {
            // Trim inputs to prevent trailing/leading whitespace issues from mobile keyboards
            $request->merge([
                'name'  => is_string($request->name) ? trim($request->name) : $request->name,
                'email' => is_string($request->email) ? strtolower(trim($request->email)) : $request->email,
                'phone' => is_string($request->phone) ? trim($request->phone) : $request->phone,
            ]);

            // Check if user with this email already exists to give a clear, descriptive response
            if ($request->filled('email')) {
                $existingUser = User::where('email', $request->email)->first();
                if ($existingUser) {
                    if ($existingUser->banned == 1) {
                        return $this->failed('An account with this email has already registered and is currently awaiting admin activation.', [
                            'email' => ['An account with this email has already registered and is currently awaiting admin activation.'],
                        ], 409);
                    }
                    return $this->failed('This email is already registered. Please log in to your account.', [
                        'email' => ['The email has already been taken. Please log in.'],
                    ], 409);
                }
            }

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:191'],
                'business_name' => ['nullable', 'string', 'max:255'],
                'email' => ['required', 'email', 'unique:users,email'],
                'password' => ['nullable', 'string', 'min:4'],
                'phone' => ['required', 'string', 'max:20'],
                'address' => ['nullable', 'string', 'max:300'],
                'division_id' => ['nullable'],
                'district_id' => ['nullable'],
                'upazila_id' => ['nullable'],
                'division' => ['nullable', 'string', 'max:255'],
                'district' => ['nullable', 'string', 'max:255'],
                'upazila' => ['nullable', 'string', 'max:255'],
                'state' => ['nullable', 'string', 'max:255'],
                'city' => ['nullable', 'string', 'max:255'],
                'seller_code' => ['nullable', 'string', 'max:20'],
            ]);

            // Passive Income: optional seller code → join that dropshipper's team. Checked before
            // the account is created, so a wrong code never leaves a half-made account behind.
            $team = app(\App\Service\SellerTeamService::class);
            $upline = null;
            if (!empty($validated['seller_code'])) {
                $upline = $team->sellerForCode($validated['seller_code']);
                $samePhone = $upline && $upline->phone
                    && substr(preg_replace('/\D+/', '', (string) $upline->phone), -10) === substr(preg_replace('/\D+/', '', (string) $validated['phone']), -10);
                if (!$upline || $samePhone) {
                    $msg = $upline ? 'নিজের কোড দিয়ে নিজের টিমে যোগ দেওয়া যায় না।' : 'এই সেলার কোডটি সঠিক নয় বা এখন সক্রিয় নেই।';

                    return $this->failed($msg, ['seller_code' => [$msg]], 422);
                }
            }

            // Use provided password or auto-generate fallback
            if (!empty($validated['password'])) {
                $rawPassword = $validated['password'];
            } else {
                $digits = !empty($validated['phone']) ? preg_replace('/\D+/', '', $validated['phone']) : '';
                $rawPassword = strlen($digits) >= 6 ? $digits : '123456';
            }

            $divInput = $validated['division_id'] ?? $validated['division'] ?? $validated['state'] ?? null;
            $distInput = $validated['district_id'] ?? $validated['district'] ?? $validated['city'] ?? null;
            $upaInput = $validated['upazila_id'] ?? $validated['upazila'] ?? null;

            $user = User::create([
                'name' => $validated['name'],
                'business_name' => $validated['business_name'] ?? null,
                'email' => $validated['email'],
                'password' => Hash::make($rawPassword),
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'division_id' => is_numeric($divInput) ? (int)$divInput : null,
                'district_id' => is_numeric($distInput) ? (int)$distInput : null,
                'upazila_id' => is_numeric($upaInput) ? (int)$upaInput : null,
                'division' => is_string($divInput) && !is_numeric($divInput) ? $divInput : null,
                'district' => is_string($distInput) && !is_numeric($distInput) ? $distInput : null,
                'upazila' => is_string($upaInput) && !is_numeric($upaInput) ? $upaInput : null,
                'user_type' => 'dropshipper',
                'banned' => 1,
                'whatsapp_consent' => true,
                'whatsapp_consent_source' => 'dropshipper_registration',
                'whatsapp_consented_at' => now(),
            ]);

            if ($upline) {
                $team->joinWithCode($user, $upline->seller_code);
            }
            // Which marketing channel they came through. Not validated: a wrong value is only ignored.
            app(\App\Service\MarketingSourceService::class)->recordRegistration($user, $request->input('source'), $request->input('heard_from'), (bool) $upline);

            $created = ApiTokenService::create($user, ['basic'], 30, 'dropshipper-register-token');

            // Admin → Settings → Auto approval: active now, or waiting for an admin.
            $approved = app(\App\Service\AutoApprovalService::class)->handleNewAccount($user);

            app(\App\Service\AdminAlertService::class)->send(
                'New dropshipper',
                trim("{$user->name}" . ($user->phone ? " ({$user->phone})" : '')) . ($approved ? ' registered and was approved automatically.' : ' registered. Waiting for activation.'),
                ['type' => 'dropshipper_registered', 'user_id' => (string) $user->id],
                $user->id,
                'user',
                'dropshipper'
            );

            return $this->success($approved
                ? 'Dropshipper registered successfully. Your account is active, you can log in now.'
                : 'Dropshipper registered successfully', [
                'token' => $created['plain'],
                'token_type' => 'Bearer',
                'expires_at' => $created['token']->expires_at,
                'user' => $user->fresh(),
                'approved' => $approved,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->storeRegistrationError($request, 'Dropshipper registration validation failed', $this->resolveUserForRegistrationLog($request), 'warning', $e);
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            $this->storeRegistrationError($request, 'Dropshipper registration failed with server error', $this->resolveUserForRegistrationLog($request), 'error', $e);
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /users/create
     */
    public function createUser(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => ['nullable', 'string', 'max:255'],
                'business_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'min:6'],
                'role' => ['nullable', Rule::in(['vendor', 'customer'])],

                'mobile' => ['nullable', 'string', 'max:50'],
                'optional_phone' => ['nullable', 'string', 'max:50'],
                'address' => ['nullable', 'string', 'max:1000'],
                'fcm_token' => ['nullable', 'string', 'max:500'],
                'status' => ['nullable', 'string', 'max:50'],

                'division_id' => ['nullable'],
                'district_id' => ['nullable'],
                'upazila_id' => ['nullable'],
                'division' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'upazila' => ['nullable', 'string', 'max:100'],
                'zone' => ['nullable', 'string', 'max:100'],
                'area' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],
                'is_banned' => ['nullable', 'boolean'],
            ]);

            $divInput = $validated['division_id'] ?? $validated['division'] ?? null;
            $distInput = $validated['district_id'] ?? $validated['district'] ?? null;
            $upaInput = $validated['upazila_id'] ?? $validated['upazila'] ?? $validated['zone'] ?? null;

            $user = User::create([
                'name' => $validated['name'] ?? null,
                'business_name' => $validated['business_name'] ?? null,
                'email' => $validated['email'] ?? null,
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'] ?? 'customer',

                'mobile' => $validated['mobile'] ?? null,
                'optional_phone' => $validated['optional_phone'] ?? null,
                'address' => $validated['address'] ?? null,
                'fcm_token' => $validated['fcm_token'] ?? null,
                'status' => $validated['status'] ?? null,

                'division_id' => is_numeric($divInput) ? (int)$divInput : null,
                'district_id' => is_numeric($distInput) ? (int)$distInput : null,
                'upazila_id' => is_numeric($upaInput) ? (int)$upaInput : null,
                'division' => is_string($divInput) && !is_numeric($divInput) ? $divInput : null,
                'district' => is_string($distInput) && !is_numeric($distInput) ? $distInput : null,
                'upazila' => is_string($upaInput) && !is_numeric($upaInput) ? $upaInput : null,

                'area' => $validated['area'] ?? null,
                'lat' => $validated['lat'] ?? null,
                'lon' => $validated['lon'] ?? null,

                'banned' => 0,
            ]);

            return $this->success('User created successfully', $user, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->storeRegistrationError($request, 'User create validation failed', $this->resolveUserForRegistrationLog($request), 'warning', $e);
            $errors = $e->errors();
            $firstError = collect($errors)->flatten()->first();
            return $this->failed($firstError ?? 'Validation failed', null, 422);
        } catch (\Throwable $e) {
            $this->storeRegistrationError($request, 'User create failed with server error', $this->resolveUserForRegistrationLog($request), 'error', $e);
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/list?role=customer&is_banned=0&status=active&per_page=20
     */
    public function listUsers(Request $request)
    {
        try {
            $query = User::query();

            if ($request->filled('role')) {
                $query->where('role', $request->role);
            }

            if ($request->filled('is_banned')) {
                $query->where('is_banned', (int) $request->is_banned);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            $perPage = (int) ($request->get('per_page', 20));
            $users = $query->latest()->paginate($perPage);

            return $this->success('Users fetched successfully', $users);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function listAdmins(Request $request)
    {
        try {
            $query = User::query();

            if ($request->filled('role')) {
                $query->where('role', $request->role);
            }

            if ($request->filled('is_banned')) {
                $query->where('is_banned', (int) $request->is_banned);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            $perPage = (int) ($request->get('per_page', 20));
            $users = $query->where('user_type', 'admin')->latest()->paginate($perPage);

            return $this->success('Admins fetched successfully', $users);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/customers?per_page=20
     */
    public function getCustomers(Request $request)
    {
        try {
            $perPage = (int) ($request->get('per_page', 20));
            $customers = User::where('role', 'customer')->latest()->paginate($perPage);

            return $this->success('Customers fetched successfully', $customers);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/vendors?per_page=20
     */
    public function getVendors(Request $request)
    {
        try {
            $perPage = (int) ($request->get('per_page', 50));
            $vendors = User::where('user_type', 'seller')->latest()->paginate($perPage);

            return $this->success('Vendors fetched successfully', $vendors);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function getDeliveryMan(Request $request)
    {
        try {
            $perPage = (int) ($request->get('per_page', 20));
            $deliveryMen = User::where('user_type', 'delivery_boy')->latest()->paginate($perPage);

            return $this->success('Delivery men fetched successfully', $deliveryMen);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/dropshippers?per_page=20
     * Filters: id, name, email, mobile/phone, search/q, per_page, all
     */
    public function getDropshipperList(Request $request)
    {
        try {
            $perPage = (int) ($request->get('per_page', 20));
            // Wallet balance from the reseller_transactions ledger, same rules as
            // OrderAccountingService::calculateUserBalances, done as subqueries so the
            // list stays one query: completed credits/debits, and money held by
            // pending/approved withdraw requests.
            $ledgerSum = fn (string $trxType) => ResellerTransaction::query()
                ->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('reseller_transactions.reseller_id', 'users.id')
                ->where('status', 'completed')
                ->where('trx_type', $trxType);
            $pendingReserved = \App\Models\WithdrawRequest::query()
                ->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('withdraw_requests.user_id', 'users.id')
                ->whereIn('status', ['pending', 'approved']);
            $hireLocked = \App\Models\FreelanceHire::lockedMoney()
                ->selectRaw('COALESCE(SUM(locked_ads + locked_fee), 0)')
                ->whereColumn('freelance_hires.dropshipper_id', 'users.id');
            if (!\Illuminate\Support\Facades\Schema::hasColumn('freelance_hires', 'money_status')) {
                $hireLocked = \App\Models\FreelanceHire::query()->selectRaw('0')->limit(1);
            }

            // Activity: how many product pages the dropshipper opened (same source as
            // the Product Click Leaderboard) and when they last did.
            $clicks = fn (string $aggregate) => \App\Models\ProductClicks::query()
                ->selectRaw($aggregate)
                ->whereColumn('product_clicks.clicked_by', 'users.id');

            $query = User::where('user_type', 'dropshipper')
                // Closed accounts (Remove dropshipper) are gone from the list; their orders stay.
                ->when(\Illuminate\Support\Facades\Schema::hasColumn('users', 'account_closed_at'), fn ($q) => $q->whereNull('account_closed_at'))
                ->withCount('orders as total_order_count')
                ->addSelect([
                    'ledger_total_credit' => $ledgerSum('credit'),
                    'ledger_total_debit' => $ledgerSum('debit'),
                    'ledger_pending_reserved' => $pendingReserved,
                    'ledger_hire_locked' => $hireLocked,
                    'product_clicks_count' => $clicks('COUNT(*)'),
                    'last_product_click_at' => $clicks('MAX(created_at)'),
                    // Lead management: is this dropshipper already a lead?
                    'lead_id' => \App\Models\Lead::query()->select('id')
                        ->whereColumn('leads.user_id', 'users.id')->whereNull('leads.deleted_at')->limit(1),
                    'lead_status' => \App\Models\Lead::query()->select('status')
                        ->whereColumn('leads.user_id', 'users.id')->whereNull('leads.deleted_at')->limit(1),
                ])
                ->withCasts(['total_order_count' => 'integer', 'product_clicks_count' => 'integer', 'lead_id' => 'integer']);

            // Inactive: no order and no product click in the last 30 days.
            if ($request->boolean('inactive')) {
                $since = now()->subDays(30);
                $query->whereDoesntHave('orders', fn ($o) => $o->where('created_at', '>=', $since))
                    ->whereNotExists(fn ($c) => $c->selectRaw('1')->from('product_clicks')
                        ->whereColumn('product_clicks.clicked_by', 'users.id')
                        ->where('product_clicks.created_at', '>=', $since));
            }

            // Response: balance = { total_credit, total_debit, net_balance, pending_reserved,
            // available_balance }, plus wallet_balance (= net_balance) for older clients.
            $withBalance = function (User $user) {
                $credit = round((float) $user->ledger_total_credit, 2);
                $debit = round((float) $user->ledger_total_debit, 2);
                $reserved = round((float) $user->ledger_pending_reserved, 2);
                $hireLocked = round((float) $user->ledger_hire_locked, 2);
                $net = round($credit - $debit, 2);

                $user->setAttribute('balance', [
                    'total_credit' => $credit,
                    'total_debit' => $debit,
                    'net_balance' => $net,
                    'pending_reserved' => $reserved,
                    'hire_locked' => $hireLocked, // locked for running ad jobs
                    'available_balance' => max(0.00, round($net - $reserved - $hireLocked, 2)),
                ]);
                $user->setAttribute('wallet_balance', $net);

                return $user->makeHidden(['ledger_total_credit', 'ledger_total_debit', 'ledger_pending_reserved', 'ledger_hire_locked']);
            };

            if ($request->filled('id')) {
                $query->where('id', $request->id);
            }

            if ($request->filled('name')) {
                $query->where('name', 'like', '%' . trim($request->name) . '%');
            }

            if ($request->filled('email')) {
                $query->where('email', 'like', '%' . trim($request->email) . '%');
            }

            $mobile = $request->input('mobile') ?? $request->input('phone');
            if (!empty($mobile)) {
                $query->where('phone', 'like', '%' . trim($mobile) . '%');
            }

            $search = $request->input('search') ?? $request->input('q');
            if (!empty($search)) {
                $search = trim($search);
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('business_name', 'like', "%{$search}%");

                    if (is_numeric($search)) {
                        $q->orWhere('id', (int) $search);
                    }
                });
            }

            if ($request->filled('all') && (int) $request->get('all') === 1) {
                return $this->success('Dropshippers fetched successfully', $query->latest()->get()->map($withBalance));
            }

            $dropshippers = $query->latest()->paginate($perPage)->through($withBalance);

            return $this->success('Dropshippers fetched successfully', $dropshippers);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function dropshipperLeaderboard(Request $request)
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $orderTotals = Order::query()
            ->select('user_id')
            ->selectRaw('COUNT(*) as total_order_count, COALESCE(SUM(reseller_profit), 0) as total_profit')
            ->selectRaw(
                'COUNT(CASE WHEN status IN (?, ?) THEN 1 END) as completed_order_count',
                Order::DROPSHIPPER_COMPLETED_STATUSES
            )
            ->whereNotNull('user_id')
            ->groupBy('user_id');

        $leaderboard = User::query()
            ->joinSub($orderTotals, 'order_totals', 'order_totals.user_id', '=', 'users.id')
            ->where('users.user_type', 'dropshipper')
            ->select(
                'users.id',
                'users.name',
                'order_totals.total_order_count',
                'order_totals.completed_order_count',
                'order_totals.total_profit'
            )
            ->withCasts(['total_order_count' => 'integer', 'completed_order_count' => 'integer', 'total_profit' => 'float'])
            ->orderByDesc('order_totals.total_order_count')
            ->orderBy('users.id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $rank = ($leaderboard->currentPage() - 1) * $leaderboard->perPage() + 1;
        $leaderboard->through(function (User $dropshipper) use (&$rank) {
            $dropshipper->rank = $rank++;

            return $dropshipper;
        });

        return $this->success('Dropshipper leaderboard fetched successfully', $leaderboard);
    }

    /**
     * GET /users/details/{id}
     */
    public function getUserDetails(Request $request, $id)
    {
        try {
            if ($deny = RecordAccess::denyUnlessOwner($request, $id, 'You can only view your own records')) {
                return $deny;
            }
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            // Dropshipper activity for the admin details header.
            if ($user->user_type === 'dropshipper') {
                $clicks = \App\Models\ProductClicks::where('clicked_by', $user->id);
                $user->setAttribute('product_clicks_count', (clone $clicks)->count());
                $user->setAttribute('last_product_click_at', (clone $clicks)->max('created_at'));
                $lead = \App\Models\Lead::where('user_id', $user->id)->first(['id', 'status']);
                $user->setAttribute('lead_id', $lead?->id);
                $user->setAttribute('lead_status', $lead?->status);
            }

            return $this->success('User fetched successfully', $user);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function getUserBalance(Request $request, $id)
    {
        try {
            if ($deny = RecordAccess::denyUnlessOwner($request, $id, 'You can only view your own records')) {
                return $deny;
            }
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }
            $query = ResellerTransaction::where('reseller_id', $user->id)
                ->where('status', 'completed');

            $credit = (float) (clone $query)->where('trx_type', 'credit')->sum('amount');
            $debit = (float) (clone $query)->where('trx_type', 'debit')->sum('amount');

            $balance = $credit - $debit;
            $resellerBalance = [
                'credit' => $credit,
                'debit' => $debit,
                'balance' => $balance,
            ];

            return $this->success('User balance fetched successfully', ['balance' => $resellerBalance]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/{id}/payout-review
     * Admin pre-check before paying a dropshipper profit directly: current
     * wallet balance, withdraw requests and order advance payments.
     */
    public function payoutReview($id)
    {
        try {
            $user = User::select('id', 'name', 'phone')->find($id);
            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            $completed = ResellerTransaction::where('reseller_id', $user->id)->where('status', 'completed');
            $credit = (float) (clone $completed)->where('trx_type', 'credit')->sum('amount');
            $debit = (float) (clone $completed)->where('trx_type', 'debit')->sum('amount');

            // pending/approved = not paid out yet
            $openStatuses = ['pending', 'approved'];
            $withdrawQuery = \App\Models\WithdrawRequest::where('user_id', $user->id);
            $recentWithdraws = (clone $withdrawQuery)
                ->orderByDesc('id')
                ->limit(5)
                ->toBase()
                ->get(['id', 'amount', 'status', 'payment_method', 'bank_reference', 'created_at', 'transferred_at']);

            $advanceQuery = Order::where('user_id', $user->id)
                ->where('advance_amount', '>', 0)
                ->whereNotIn('advance_status', ['none']);
            // toBase(): plain rows, so Order's $appends accessors (which need
            // status, relations, etc.) don't run on this partial column set.
            $recentAdvances = (clone $advanceQuery)
                ->orderByDesc('id')
                ->limit(5)
                ->toBase()
                ->get(['id', 'order_number', 'advance_amount', 'advance_status', 'advance_payment_method', 'advance_trx_id', 'advance_verified_at', 'created_at']);

            return $this->success('Payout review fetched successfully', [
                'user' => $user,
                'balance' => [
                    'credit' => round($credit, 2),
                    'debit' => round($debit, 2),
                    'balance' => round($credit - $debit, 2),
                    'hire_locked' => app(\App\Service\OrderAccountingService::class)->calculateUserBalances((int) $user->id)['hire_locked'],
                ],
                'withdraws' => [
                    'open_count' => (clone $withdrawQuery)->whereIn('status', $openStatuses)->count(),
                    'open_amount' => round((float) (clone $withdrawQuery)->whereIn('status', $openStatuses)->sum('amount'), 2),
                    'total_count' => (clone $withdrawQuery)->count(),
                    'recent' => $recentWithdraws,
                ],
                'advances' => [
                    'total_count' => (clone $advanceQuery)->count(),
                    'approved_amount' => round((float) (clone $advanceQuery)->where('advance_status', 'approved')->sum('advance_amount'), 2),
                    'pending_count' => (clone $advanceQuery)->whereIn('advance_status', ['pending', 'submitted'])->count(),
                    'pending_amount' => round((float) (clone $advanceQuery)->whereIn('advance_status', ['pending', 'submitted'])->sum('advance_amount'), 2),
                    'recent' => $recentAdvances,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /users/edituserprofile/{id}
     * Admin edits a dropshipper profile and records a before/after audit entry.
     */
    public function editUserProfile(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
                'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
                'address' => ['sometimes', 'nullable', 'string', 'max:300'],
                'password' => ['sometimes', 'required', 'string', 'min:5'],
            ]);

            $user = User::where('user_type', 'dropshipper')->find($id);
            if (!$user) {
                return $this->failed('Dropshipper not found', null, 404);
            }

            $actor = $request->attributes->get('api_user') ?? $request->user();
            $previous = [];
            $updated = [];

            DB::transaction(function () use ($user, $validated, $actor, $request, &$previous, &$updated) {
                foreach (['name', 'email', 'phone', 'address'] as $field) {
                    if (array_key_exists($field, $validated) && $user->{$field} !== $validated[$field]) {
                        $previous[$field] = $user->{$field};
                        $updated[$field] = $validated[$field];
                        $user->{$field} = $validated[$field];
                    }
                }

                if (array_key_exists('password', $validated)) {
                    // Never persist a password or password hash in the audit log.
                    $previous['password'] = '[redacted]';
                    $updated['password'] = '[changed]';
                    $user->password = Hash::make($validated['password']);
                }

                if ($updated) {
                    $user->save();
                    UserEditLog::create([
                        'user_id' => $user->id,
                        'edited_by' => $actor->id,
                        'previous_values' => $previous,
                        'new_values' => $updated,
                        'created_at' => now(),
                    ]);
                }

                if (array_key_exists('password', $validated)) {
                    \App\Models\PasswordChangeLog::record($user, $actor, \App\Models\PasswordChangeLog::TYPE_ADMIN_RESET, $request, 'Set from Edit profile');
                }
            });

            return $this->success('Dropshipper profile updated successfully', $user->only(['id', 'name', 'email', 'phone', 'address', 'user_type']));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            report($e);
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /users/update/{id}
     */
    public function updateUser(Request $request, $id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            $actor = $request->user();
            $isAdmin = $actor?->canManagePlatformAccounts();
            if (!$isAdmin && (!$actor || $actor->banned !== 0 || (int) $actor->id !== (int) $user->id)) {
                return $this->failed('Not allowed to update this user', null, 403);
            }

            $validated = $request->validate([
                'name' => ['nullable', 'string', 'max:255'],
                'business_name' => ['nullable', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'password' => ['nullable', 'string', 'min:6'],
                'role' => ['nullable', Rule::in(['admin', 'vendor', 'customer'])],

                'mobile' => ['nullable', 'string', 'max:50'],
                'optional_phone' => ['nullable', 'string', 'max:50'],
                'address' => ['nullable', 'string', 'max:1000'],
                'fcm_token' => ['nullable', 'string', 'max:500'],
                'status' => ['nullable', 'string', 'max:50'],

                'division_id' => ['nullable'],
                'district_id' => ['nullable'],
                'upazila_id' => ['nullable'],
                'division' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'upazila' => ['nullable', 'string', 'max:100'],
                'zone' => ['nullable', 'string', 'max:100'],
                'area' => ['nullable', 'string', 'max:100'],
                'lat' => ['nullable', 'numeric'],
                'lon' => ['nullable', 'numeric'],

                'is_banned' => ['nullable', 'boolean'],
            ]);

            if ($user->account_closed_at) {
                return $this->failed('This account was closed and cannot be edited.', null, 422);
            }

            if (!$isAdmin && (
                (array_key_exists('role', $validated) && $validated['role'] !== $user->role)
                || (isset($validated['is_banned']) && (int) $validated['is_banned'] !== $user->banned)
            )) {
                return $this->failed('Not allowed to change role or activation status', null, 403);
            }

            $user->fill([
                'name' => array_key_exists('name', $validated) ? $validated['name'] : $user->name,
                'business_name' => array_key_exists('business_name', $validated) ? $validated['business_name'] : $user->business_name,
                'email' => array_key_exists('email', $validated) ? $validated['email'] : $user->email,
                'role' => array_key_exists('role', $validated) ? $validated['role'] : $user->role,

                'mobile' => array_key_exists('mobile', $validated) ? $validated['mobile'] : $user->mobile,
                'optional_phone' => array_key_exists('optional_phone', $validated) ? $validated['optional_phone'] : $user->optional_phone,
                'address' => array_key_exists('address', $validated) ? $validated['address'] : $user->address,
                'fcm_token' => array_key_exists('fcm_token', $validated) ? $validated['fcm_token'] : $user->fcm_token,
                'status' => array_key_exists('status', $validated) ? $validated['status'] : $user->status,

                'division_id' => array_key_exists('division_id', $validated) ? $validated['division_id'] : $user->division_id,
                'district_id' => array_key_exists('district_id', $validated) ? $validated['district_id'] : $user->district_id,
                'upazila_id' => array_key_exists('upazila_id', $validated) ? $validated['upazila_id'] : $user->upazila_id,
                'division' => array_key_exists('division', $validated) ? $validated['division'] : $user->division,
                'district' => array_key_exists('district', $validated) ? $validated['district'] : $user->district,
                'upazila' => array_key_exists('upazila', $validated) ? $validated['upazila'] : (array_key_exists('zone', $validated) ? $validated['zone'] : $user->upazila),
                'area' => array_key_exists('area', $validated) ? $validated['area'] : $user->area,
                'lat' => array_key_exists('lat', $validated) ? $validated['lat'] : $user->lat,
                'lon' => array_key_exists('lon', $validated) ? $validated['lon'] : $user->lon,

                'banned' => array_key_exists('banned', $validated) ? (int) $validated['banned'] : (array_key_exists('is_banned', $validated) ? ($validated['is_banned'] ? 1 : 0) : $user->banned),
            ]);

            if (!empty($validated['password'])) {
                $user->password = Hash::make($validated['password']);
            }

            $user->save();

            return $this->success('User updated successfully', $user);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    private function normalizePhoneForSms(?string $phone): ?string
    {
        if (!$phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (!$digits) {
            return null;
        }

        if (str_starts_with($digits, '880')) {
            return $digits;
        }

        if (str_starts_with($digits, '0')) {
            return '88' . $digits;
        }

        if (strlen($digits) === 10) {
            return '880' . $digits;
        }

        return $digits;
    }

    private function sendDropshipperUnbannedSms(User $user): void
    {
        $rawPhone = $user->phone ?? $user->mobile ?? null;
        $receiver = $this->normalizePhoneForSms($rawPhone);

        if (!$receiver) {
            return;
        }

        // Only send if user is a dropshipper (or customer/unspecified dropshipper registration)
        if ($user->user_type && !in_array($user->user_type, ['dropshipper', 'customer'])) {
            return;
        }

        try {
            $name = trim((string) ($user->name ?? ''));
            $greeting = $name !== '' ? "Hi {$name} ," : "Hi ,";
            $message = "{$greeting} Your ResellerBrain Account is activated , Please feel free to get any support. whatsapp 01941606310. Visit https://resellerbrain.com for more details. Thank you.";

            $smsService = app(MuthobartaSmsService::class);
            $smsService->send($receiver, $message, 'account_activation');
        } catch (\Throwable $e) {
            Log::warning('Failed to send dropshipper unban SMS: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'phone'   => $receiver,
            ]);
        }
    }

    private function dispatchDropshipperWhatsAppActivation(User $user): void
    {
        try {
            if ($user->user_type && !in_array($user->user_type, ['dropshipper', 'customer'])) {
                return;
            }

            SendWhatsAppActivationJob::dispatch($user)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch WhatsApp activation notification: ' . $e->getMessage(), [
                'user_id' => $user->id,
            ]);
        }
    }

    /**
     * PATCH /users/{id}/dropshipper-flags  {is_verified?: bool, advance_exempt?: bool}  (admin:accounts)
     *
     * - is_verified: the admin's verified badge (trust mark) for this dropshipper.
     * - advance_exempt: no reliability deposit on this dropshipper's orders, even before 5
     *   completed orders. Switching it on also clears deposits that are still waiting on
     *   their open orders (nothing paid and no recharge waiting for verification).
     * Every change is written to user_edit_logs.
     */
    public function setDropshipperFlags(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'is_verified' => ['sometimes', 'boolean'],
                'advance_exempt' => ['sometimes', 'boolean'],
            ]);
            if (!$validated) {
                return $this->failed('Nothing to change: send is_verified and/or advance_exempt.', null, 422);
            }

            $user = User::find($id);
            if (!$user || $user->user_type !== 'dropshipper') {
                return $this->failed('Dropshipper not found', null, 404);
            }

            $adminId = $request->user()?->id;
            $previous = ['is_verified' => $user->is_verified, 'advance_exempt' => (bool) $user->advance_exempt];
            $waived = [];

            DB::transaction(function () use ($user, $validated, $adminId, &$waived) {
                if (array_key_exists('is_verified', $validated) && (bool) $validated['is_verified'] !== $user->is_verified) {
                    $user->forceFill($validated['is_verified']
                        ? ['verified_at' => now(), 'verified_by' => $adminId]
                        : ['verified_at' => null, 'verified_by' => null]);
                }

                if (array_key_exists('advance_exempt', $validated) && (bool) $validated['advance_exempt'] !== (bool) $user->advance_exempt) {
                    $on = (bool) $validated['advance_exempt'];
                    $user->forceFill([
                        'advance_exempt' => $on,
                        'advance_exempt_at' => $on ? now() : null,
                        'advance_exempt_by' => $on ? $adminId : null,
                    ]);

                    if ($on) {
                        $waived = $this->waiveWaitingDeposits($user, $adminId);
                    }
                }

                $user->save();
            });

            $user->refresh();
            $now = ['is_verified' => $user->is_verified, 'advance_exempt' => (bool) $user->advance_exempt];
            if ($now !== $previous && $adminId) {
                UserEditLog::create([
                    'user_id' => $user->id,
                    'edited_by' => $adminId,
                    'previous_values' => $previous,
                    'new_values' => $now + ($waived ? ['waived_deposit_orders' => $waived] : []),
                    'created_at' => now(),
                ]);
            }

            return $this->success('Dropshipper updated', [
                'user' => $user,
                'waived_deposit_orders' => $waived,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Open orders still waiting for a deposit that was never paid: the deposit is no longer
     * needed. Orders with a submitted payment or a recharge waiting for verification are left
     * alone so the admin can still decide on that money. Returns the waived order numbers.
     */
    private function waiveWaitingDeposits(User $user, ?int $adminId): array
    {
        $waitingRecharge = \App\Models\WalletTopup::where('user_id', $user->id)->where('status', 'pending')
            ->whereNotNull('order_id')->pluck('order_id')->all();

        $orders = Order::where('user_id', $user->id)
            ->where('advance_status', 'pending')
            ->where(fn ($q) => $q->whereNull('advance_trx_id')->orWhere('advance_trx_id', ''))
            ->whereNotIn('status', [6, 7, 8, 9, 10, 11, 13])
            ->when($waitingRecharge, fn ($q) => $q->whereNotIn('id', $waitingRecharge))
            ->get(['id', 'order_number', 'advance_admin_note']);

        foreach ($orders as $order) {
            $order->forceFill([
                'advance_status' => 'none',
                'advance_amount' => 0,
                'advance_admin_note' => trim("Deposit not needed: dropshipper exempted by admin #{$adminId}. " . ($order->advance_admin_note ?? '')),
            ])->save();
        }

        return $orders->pluck('order_number')->all();
    }

    /**
     * PATCH /users/ban/{id}
     */
    public function banToggle($id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            if ($user->account_closed_at && $user->banned) {
                return $this->failed('This account was closed and cannot be activated again.', null, 422);
            }

            // Toggle banned status using only 'banned' column
            $user->banned = !$user->banned;
            $user->save();

            $status = $user->banned ? 'banned' : 'unbanned';

            if (!$user->banned) {
                $this->sendDropshipperUnbannedSms($user);
                $this->dispatchDropshipperWhatsAppActivation($user);
            }

            return $this->success("User {$status} successfully", $user);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /users/{id}/employee-status  {banned: bool}  (admin:accounts)
     * Ban or reactivate an admin employee. Explicit value, not a toggle, so a
     * double click can't flip it back. Banning signs them out everywhere.
     */
    public function setEmployeeStatus(Request $request, $id)
    {
        try {
            $validated = $request->validate(['banned' => ['required', 'boolean']]);
            $banned = (bool) $validated['banned'];

            $actor = $request->attributes->get('api_user') ?? $request->user();
            $employee = User::where('user_type', 'admin')->find($id);
            if (!$employee) {
                return $this->failed('Employee not found', null, 404);
            }
            if ($actor && (int) $actor->id === (int) $employee->id) {
                return $this->failed('You cannot change your own status.', null, 422);
            }

            return DB::transaction(function () use ($employee, $banned) {
                if ($banned && (int) $employee->banned === 0) {
                    $otherActiveAdmins = User::where('user_type', 'admin')
                        ->where('banned', 0)
                        ->where('id', '!=', $employee->id)
                        ->lockForUpdate()
                        ->count();
                    if ($otherActiveAdmins === 0) {
                        return $this->failed('At least one admin must stay active.', null, 422);
                    }
                }

                $employee->banned = $banned ? 1 : 0;
                $employee->save();

                if ($banned) {
                    \App\Models\ApiToken::where('user_id', $employee->id)->update(['is_revoked' => true]);
                }

                return $this->success(
                    $banned ? 'Employee banned and signed out of all devices.' : 'Employee reactivated.',
                    $employee->only(['id', 'name', 'email', 'phone', 'user_type', 'role', 'banned'])
                );
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /users/unban/{id}
     */
    public function unbanUser($id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            if ($user->account_closed_at) {
                return $this->failed('This account was closed and cannot be activated again.', null, 422);
            }

            $user->banned = 0;
            $user->save();

            $this->sendDropshipperUnbannedSms($user);
            $this->dispatchDropshipperWhatsAppActivation($user);

            return $this->success('User unbanned successfully', $user);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /users/delete/{id}
     */
    public function deleteUser($id)
    {
        try {
            $user = User::find($id);

            if (!$user) {
                return $this->failed('User not found', null, 404);
            }

            // Dropshippers have orders and wallet history: use the checked remove flow instead.
            if ($user->user_type === 'dropshipper') {
                return $this->failed('Use Admin → Dropshippers → Remove for dropshipper accounts.', null, 422);
            }

            $user->delete();

            return $this->success('User deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /users/number-exists?number=...
     * Returns whether the given phone number exists for any user.
     */
    public function numberExists(Request $request)
    {
        try {
            $validated = $request->validate([
                'number' => ['required', 'string', 'max:100'],
            ]);

            $number = $validated['number'];

            $exists = User::where('mobile', $number)
                ->orWhere('optional_phone', $number)
                ->exists();

            return $this->success('Number lookup completed', ['exists' => (bool) $exists]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
