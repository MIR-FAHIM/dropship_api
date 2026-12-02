<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserEditLog;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The logged-in user's own profile (reseller panel → Profile → Info / Contact tabs).
 *  GET /me/profile
 *  PUT /me/profile/info     {name, business_name, address, division, district, upazila (+ ids)}
 *  PUT /me/profile/contact  {support_phone, whatsapp_number, show_support_on_invoice}
 *
 * Only these fields can be changed here. The login phone and email, password, role, ban and
 * verification are not editable from this screen. Every change goes to user_edit_logs.
 */
class MyProfileController extends Controller
{
    private const BD_PHONE = '/^01[3-9]\d{8}$/';

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    private function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'business_name' => $user->business_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'address' => $user->address,
            'division' => $user->division,
            'district' => $user->district,
            'upazila' => $user->upazila,
            'division_id' => $user->division_id,
            'district_id' => $user->district_id,
            'upazila_id' => $user->upazila_id,
            'support_phone' => $user->support_phone,
            'whatsapp_number' => $user->whatsapp_number,
            'show_support_on_invoice' => (bool) $user->show_support_on_invoice,
            'is_verified' => $user->is_verified,
            'banned' => (int) $user->banned,
            'avatar' => $user->avatar_original ?: $user->avatar,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    private function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    private function saveWithLog(Request $request, User $user, array $changes): User
    {
        $before = array_intersect_key($user->only(array_keys($changes)), $changes);
        $user->forceFill($changes);
        if (!$user->isDirty()) {
            return $user;
        }
        $dirty = array_keys($user->getDirty());
        $user->save();
        UserEditLog::create([
            'user_id' => $user->id,
            'edited_by' => $user->id,
            'previous_values' => array_intersect_key($before, array_flip($dirty)),
            'new_values' => array_intersect_key($changes, array_flip($dirty)),
            'created_at' => now(),
        ]);

        return $user;
    }

    public function show(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $this->failed('Login required', null, 401);
        }

        return $this->success('Profile fetched', $this->payload($user->fresh()));
    }

    public function updateInfo(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $this->failed('Login required', null, 401);
        }

        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:255'],
                'business_name' => [$user->user_type === 'dropshipper' ? 'required' : 'nullable', 'string', 'min:2', 'max:255'],
                'address' => ['nullable', 'string', 'max:1000'],
                'division' => ['nullable', 'string', 'max:100'],
                'district' => ['nullable', 'string', 'max:100'],
                'upazila' => ['nullable', 'string', 'max:100'],
                'division_id' => ['nullable', 'integer'],
                'district_id' => ['nullable', 'integer'],
                'upazila_id' => ['nullable', 'integer'],
            ], [
                'business_name.required' => 'শপ বা পেইজ নাম দিন।',
                'name.required' => 'আপনার নাম দিন।',
            ]);
        } catch (ValidationException $e) {
            return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        }

        $changes = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
        $user = $this->saveWithLog($request, $user, $changes);

        return $this->success('প্রোফাইল তথ্য সেভ হয়েছে।', $this->payload($user->fresh()));
    }

    public function updateContact(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $this->failed('Login required', null, 401);
        }

        $request->merge([
            'support_phone' => $this->normalizePhone($request->input('support_phone')),
            'whatsapp_number' => $this->normalizePhone($request->input('whatsapp_number')),
        ]);

        try {
            $data = $request->validate([
                'support_phone' => ['nullable', 'regex:' . self::BD_PHONE, 'required_if:show_support_on_invoice,true,1'],
                'whatsapp_number' => ['nullable', 'regex:' . self::BD_PHONE],
                'show_support_on_invoice' => ['required', 'boolean'],
            ], [
                'support_phone.regex' => 'সঠিক ১১ ডিজিটের সাপোর্ট নাম্বার দিন (যেমন: 017XXXXXXXX)।',
                'whatsapp_number.regex' => 'সঠিক ১১ ডিজিটের WhatsApp নাম্বার দিন (যেমন: 017XXXXXXXX)।',
                'support_phone.required_if' => 'ইনভয়েসে দেখাতে চাইলে সাপোর্ট নাম্বার দিন।',
                'show_support_on_invoice.required' => 'সাপোর্ট নাম্বার ইনভয়েসে দেখাবেন কিনা নির্বাচন করুন।',
            ]);
        } catch (ValidationException $e) {
            return $this->failed(collect($e->errors())->flatten()->first() ?: 'Validation failed', $e->errors(), 422);
        }

        $user = $this->saveWithLog($request, $user, [
            'support_phone' => $data['support_phone'] ?? null,
            'whatsapp_number' => $data['whatsapp_number'] ?? null,
            'show_support_on_invoice' => (bool) $data['show_support_on_invoice'],
        ]);

        return $this->success('যোগাযোগের তথ্য সেভ হয়েছে।', $this->payload($user->fresh()));
    }
}
