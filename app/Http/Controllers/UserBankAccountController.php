<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\UserBankAccount;
use App\Models\WithdrawRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Where a dropshipper wants withdrawals paid (Profile → Withdrawal Bank/MFS, /app/add-payment-account).
 *
 *  - Bank: bank name, account holder name and account number are required; branch and routing optional.
 *  - MFS (bKash, Nagad…): an 11-digit mobile wallet number; account name optional.
 *
 * A user only sees and changes their own accounts (admins: anyone's). "Remove" deactivates the
 * account instead of deleting it, so past withdrawals still show where the money went.
 */
class UserBankAccountController extends Controller
{
	private const BD_PHONE = '/^01[3-9]\d{8}$/';

	private function failed(string $message, $errors = null, int $code = 422)
	{
		return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
	}

	private function viewer(Request $request): ?User
	{
		return $request->attributes->get('api_user') ?? $request->user();
	}

	private function isAdmin(?User $user): bool
	{
		return $user !== null && (bool) array_intersect(
			[strtolower((string) $user->user_type), strtolower((string) $user->role)],
			['admin', 'superadmin']
		);
	}

	private function isBank(?PaymentMethod $method): bool
	{
		return $method !== null && (strtolower((string) $method->type) === 'bank' || str_contains(strtolower((string) $method->name), 'bank'));
	}

	private function normalizeMobile(string $value): string
	{
		$digits = preg_replace('/\D+/', '', strtr($value, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));

		return preg_replace('/^880/', '0', $digits);
	}

	/**
	 * Validate and shape the account fields for the chosen payment method.
	 *
	 * @throws ValidationException
	 */
	private function accountFields(Request $request): array
	{
		$data = $request->validate([
			'payment_method_id' => ['required', 'exists:payment_methods,id'],
			'bank_name' => ['nullable', 'string', 'max:255'],
			'acc_name' => ['nullable', 'string', 'max:255'],
			'account_no' => ['required', 'string', 'max:64'],
			'branch' => ['nullable', 'string', 'max:255'],
			'route' => ['nullable', 'string', 'max:64'],
		], [
			'payment_method_id.required' => 'পেমেন্ট মেথড নির্বাচন করুন।',
			'account_no.required' => 'অ্যাকাউন্ট নম্বর দিন।',
		]);

		$method = PaymentMethod::find($data['payment_method_id']);
		$accountNo = trim($data['account_no']);

		if ($this->isBank($method)) {
			if (trim((string) ($data['bank_name'] ?? '')) === '') {
				throw ValidationException::withMessages(['bank_name' => 'ব্যাংকের নাম দিন।']);
			}
			if (trim((string) ($data['acc_name'] ?? '')) === '') {
				throw ValidationException::withMessages(['acc_name' => 'অ্যাকাউন্টের নাম (অ্যাকাউন্ট হোল্ডারের নাম) দিন।']);
			}
			if (!preg_match('/^[0-9\- ]{6,30}$/', $accountNo)) {
				throw ValidationException::withMessages(['account_no' => 'সঠিক ব্যাংক অ্যাকাউন্ট নম্বর দিন (শুধু সংখ্যা)।']);
			}

			return [
				'payment_method_id' => $method->id,
				'type' => $method->type ?: 'Bank',
				'bank_name' => trim($data['bank_name']),
				'acc_name' => trim($data['acc_name']),
				'account_no' => preg_replace('/\s+/', '', $accountNo),
				'branch' => isset($data['branch']) ? trim($data['branch']) : null,
				'route' => isset($data['route']) ? trim($data['route']) : null,
			];
		}

		$mobile = $this->normalizeMobile($accountNo);
		if (!preg_match(self::BD_PHONE, $mobile)) {
			throw ValidationException::withMessages(['account_no' => "সঠিক ১১ ডিজিটের {$method->name} নম্বর দিন (যেমন: 017XXXXXXXX)।"]);
		}

		return [
			'payment_method_id' => $method->id,
			'type' => $method->type ?: 'MFS',
			'bank_name' => $method->name,
			'acc_name' => isset($data['acc_name']) && trim($data['acc_name']) !== '' ? trim($data['acc_name']) : null,
			'account_no' => $mobile,
			'branch' => null,
			'route' => null,
		];
	}

	private function present(UserBankAccount $a): array
	{
		return [
			'id' => $a->id,
			'user_id' => $a->user_id,
			'payment_method_id' => $a->payment_method_id,
			'payment_method' => $a->paymentMethod ? ['id' => $a->paymentMethod->id, 'name' => $a->paymentMethod->name, 'type' => $a->paymentMethod->type] : null,
			'type' => $a->type,
			'bank_name' => $a->bank_name,
			'acc_name' => $a->acc_name,
			'account_no' => $a->account_no,
			'branch' => $a->branch,
			'route' => $a->route,
			'is_active' => (bool) $a->is_active,
			'created_at' => $a->created_at?->toIso8601String(),
		];
	}

	// Add a new payment method (admin)
	public function addPaymentMethod(Request $request)
	{
		$validated = $request->validate([
			'name' => 'required|string|max:255',
			'is_active' => 'boolean',
			'type' => 'nullable|string|max:255',
			'logo' => 'nullable|string|max:255',
			'note' => 'nullable|string',
		]);

		$paymentMethod = PaymentMethod::create($validated);

		return response()->json(['status' => 'success', 'data' => $paymentMethod], 201);
	}

	// Get all payment methods
	public function getPaymentMethod()
	{
		$methods = PaymentMethod::all();

		return response()->json(['status' => 'success', 'data' => $methods]);
	}

	// Add a bank / MFS account (your own; an admin may add for a user_id)
	public function addUserBankAccount(Request $request)
	{
		$viewer = $this->viewer($request);
		if (!$viewer) {
			return $this->failed('Login required', null, 401);
		}
		$userId = $this->isAdmin($viewer) && $request->filled('user_id') ? (int) $request->input('user_id') : (int) $viewer->id;
		if ($this->isAdmin($viewer) && !User::whereKey($userId)->exists()) {
			return $this->failed('User not found', null, 404);
		}

		try {
			$fields = $this->accountFields($request);
		} catch (ValidationException $e) {
			return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors());
		}

		$existing = UserBankAccount::where('user_id', $userId)
			->where('payment_method_id', $fields['payment_method_id'])
			->where('account_no', $fields['account_no'])
			->first();
		if ($existing && $existing->is_active) {
			return $this->failed('এই অ্যাকাউন্টটি আগেই যোগ করা আছে।');
		}
		if ($existing) {
			// Was removed before: bring it back with the new details.
			$existing->update($fields + ['is_active' => true]);
			$account = $existing;
		} else {
			$account = UserBankAccount::create($fields + ['user_id' => $userId, 'is_active' => true]);
		}

		return response()->json(['status' => 'success', 'message' => 'অ্যাকাউন্ট যোগ হয়েছে।', 'data' => $this->present($account->load('paymentMethod'))], 201);
	}

	// A user's accounts (own, or any for admins). ?active=1 returns only active ones.
	public function getUserBankAccount(Request $request, $id)
	{
		$viewer = $this->viewer($request);
		if (!$viewer || (!$this->isAdmin($viewer) && (int) $viewer->id !== (int) $id)) {
			return $this->failed('You can only view your own payment accounts.', null, 403);
		}

		$accounts = UserBankAccount::with('paymentMethod')
			->where('user_id', $id)
			->when($request->boolean('active'), fn ($q) => $q->where('is_active', true))
			->orderByDesc('is_active')
			->latest('id')
			->get()
			->map(fn (UserBankAccount $a) => $this->present($a));

		return response()->json(['status' => 'success', 'data' => $accounts]);
	}

	// Edit your own account
	public function updateUserBankAccount(Request $request, $id)
	{
		$viewer = $this->viewer($request);
		$account = UserBankAccount::find($id);
		if (!$viewer || !$account || (!$this->isAdmin($viewer) && (int) $account->user_id !== (int) $viewer->id)) {
			return $this->failed('Payment account not found', null, 404);
		}
		if (WithdrawRequest::where('bank_id', $account->id)->whereIn('status', ['pending', 'approved'])->exists()) {
			return $this->failed('এই অ্যাকাউন্টে একটি উইথড্র অনুরোধ চলমান আছে। সেটি শেষ হওয়ার পর পরিবর্তন করুন।');
		}

		try {
			$fields = $this->accountFields($request);
		} catch (ValidationException $e) {
			return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors());
		}

		$duplicate = UserBankAccount::where('user_id', $account->user_id)->where('id', '!=', $account->id)
			->where('payment_method_id', $fields['payment_method_id'])->where('account_no', $fields['account_no'])
			->where('is_active', true)->exists();
		if ($duplicate) {
			return $this->failed('এই অ্যাকাউন্টটি আগেই যোগ করা আছে।');
		}

		$account->update($fields);

		return response()->json(['status' => 'success', 'message' => 'অ্যাকাউন্ট আপডেট হয়েছে।', 'data' => $this->present($account->fresh('paymentMethod'))]);
	}

	// Remove (deactivate) your own account
	public function deleteUserBankAccount(Request $request, $id)
	{
		$viewer = $this->viewer($request);
		$account = UserBankAccount::find($id);
		if (!$viewer || !$account || (!$this->isAdmin($viewer) && (int) $account->user_id !== (int) $viewer->id)) {
			return $this->failed('Payment account not found', null, 404);
		}
		if (WithdrawRequest::where('bank_id', $account->id)->whereIn('status', ['pending', 'approved'])->exists()) {
			return $this->failed('এই অ্যাকাউন্টে একটি উইথড্র অনুরোধ চলমান আছে। সেটি শেষ হওয়ার পর মুছুন।');
		}

		$account->update(['is_active' => false]);

		return response()->json(['status' => 'success', 'message' => 'অ্যাকাউন্ট মুছে ফেলা হয়েছে।']);
	}
}
