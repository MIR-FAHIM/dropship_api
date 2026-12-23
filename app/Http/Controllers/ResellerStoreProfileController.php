<?php

namespace App\Http\Controllers;

use App\Models\ResellerStoreProfile;
use App\Service\ApiTokenService;
use App\Service\MetaConversionsService;
use App\Service\PublicShopData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ResellerStoreProfileController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    private function logoRules(Request $request, bool $isUpdate = false): array
    {
        $presence = $isUpdate ? 'sometimes' : 'nullable';

        if ($request->hasFile('logo')) {
            return [$presence, 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];
        }

        return [$presence, 'nullable', 'string', 'max:255'];
    }

    private function storeLogo(Request $request, int $resellerId): ?string
    {
        if (!$request->hasFile('logo')) {
            return null;
        }

        return $request->file('logo')->store("reseller-store-profiles/{$resellerId}", 'public');
    }

    private function deleteOldLogo(?string $path): void
    {
        if (!$path || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    /** Accept "1234 5678" or " 1234" pasted from Events Manager: keep digits only. */
    private function normalizePixelId(Request $request): void
    {
        if ($request->has('facebook_pixel_id')) {
            $raw = trim((string) $request->input('facebook_pixel_id'));
            $digits = preg_replace('/[ -]+/', '', $raw);
            $request->merge(['facebook_pixel_id' => $digits === '' ? null : $digits]);
        }
    }

    private function isAdmin($user): bool
    {
        $roles = array_filter([
            strtolower((string) ($user->user_type ?? '')),
            strtolower((string) ($user->role ?? '')),
        ]);

        return (bool) array_intersect($roles, ['admin', 'superadmin']);
    }

    /** Only the store's own reseller (or an admin) may change it: it holds their Pixel and Conversions API token. */
    private function canManage(Request $request, int $resellerId): bool
    {
        $user = $request->attributes->get('api_user') ?? $request->user();

        return $user && ((int) $user->id === $resellerId || $this->isAdmin($user));
    }

    /**
     * Conversions API token: only replaced when a new one is typed, removed with clear_facebook_capi_token.
     * It is never sent back to the browser (hidden on the model).
     */
    private function tokenChange(Request $request): array
    {
        if ($request->boolean('clear_facebook_capi_token')) {
            return ['facebook_capi_token' => null];
        }

        $token = trim((string) $request->input('facebook_capi_token', ''));

        return $token === '' ? [] : ['facebook_capi_token' => $token];
    }

    /** Public endpoints: the reseller's account goes only to the reseller and admins. */
    private function profileFor(Request $request, ResellerStoreProfile $profile): ResellerStoreProfile|array
    {
        $viewer = ApiTokenService::resolveUser($request->bearerToken());

        return PublicShopData::mayManageShop($viewer, $profile->reseller_id)
            ? $profile->load('reseller')
            : PublicShopData::storeProfile($profile);
    }

    public function add(Request $request)
    {
        try {
            if (!$this->canManage($request, (int) $request->input('reseller_id'))) {
                return $this->failed('You can only create your own store profile', null, 403);
            }

            $this->normalizePixelId($request);
            $validated = $request->validate([
                'reseller_id' => ['required', 'integer', 'exists:users,id', 'unique:reseller_store_profiles,reseller_id'],
                'shop_name' => ['nullable', 'string', 'max:255'],
                'logo' => $this->logoRules($request),
                'phone' => ['nullable', 'string', 'max:50'],
                'whatsapp' => ['nullable', 'string', 'max:50'],
                'address' => ['nullable', 'string'],
                'details' => ['nullable', 'string'],
                'facebook_url' => ['nullable', 'string', 'max:255'],
                // Only the numeric ID: the page builds the Pixel script itself, never from reseller input.
                'facebook_pixel_id' => ['nullable', 'string', 'regex:/^[0-9]{10,20}$/'],
                'facebook_capi_token' => ['nullable', 'string', 'max:1000'],
                'website' => ['nullable', 'string', 'max:255'],
                'theme' => ['nullable', 'string', 'max:255'],
                'status' => ['nullable', 'string', 'max:50'],
            ]);
            unset($validated['facebook_capi_token']);
            $validated += $this->tokenChange($request);

            $logoPath = $this->storeLogo($request, (int) $validated['reseller_id']);
            if ($logoPath) {
                $validated['logo'] = $logoPath;
            }

            $profile = ResellerStoreProfile::create($validated);

            return $this->success('Reseller store profile created successfully', $profile->load('reseller'), 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $profile = ResellerStoreProfile::find($id);

            if (!$profile) {
                return $this->failed('Reseller store profile not found', null, 404);
            }

            if (!$this->canManage($request, (int) $profile->reseller_id)) {
                return $this->failed('You can only edit your own store profile', null, 403);
            }

            $this->normalizePixelId($request);
            $validated = $request->validate([
                'reseller_id' => [
                    'sometimes',
                    'integer',
                    'exists:users,id',
                    Rule::unique('reseller_store_profiles', 'reseller_id')->ignore($profile->id),
                ],
                'shop_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'logo' => $this->logoRules($request, true),
                'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
                'whatsapp' => ['sometimes', 'nullable', 'string', 'max:50'],
                'address' => ['sometimes', 'nullable', 'string'],
                'details' => ['sometimes', 'nullable', 'string'],
                'facebook_url' => ['sometimes', 'nullable', 'string', 'max:255'],
                'facebook_pixel_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{10,20}$/'],
                'facebook_capi_token' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'website' => ['sometimes', 'nullable', 'string', 'max:255'],
                'theme' => ['sometimes', 'nullable', 'string', 'max:255'],
                'status' => ['sometimes', 'nullable', 'string', 'max:50'],
            ]);
            unset($validated['facebook_capi_token']);
            $validated += $this->tokenChange($request);

            // A reseller can't move their store to another account.
            $user = $request->attributes->get('api_user') ?? $request->user();
            if (!$this->isAdmin($user)) {
                unset($validated['reseller_id']);
            }

            $logoPath = $this->storeLogo($request, (int) ($validated['reseller_id'] ?? $profile->reseller_id));
            if ($logoPath) {
                $this->deleteOldLogo($profile->logo);
                $validated['logo'] = $logoPath;
            }

            $profile->update($validated);

            return $this->success('Reseller store profile updated successfully', $profile->load('reseller'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function details(Request $request, $id)
    {
        try {
            $profile = ResellerStoreProfile::find($id);

            if (!$profile) {
                return $this->failed('Reseller store profile not found', null, 404);
            }

            return $this->success('Reseller store profile fetched successfully', $this->profileFor($request, $profile));
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Facebook Pixel phase 2: send a test event with the code from Events Manager → Test events,
     * so the reseller sees right away whether their Pixel ID + access token work.
     */
    public function metaTest(Request $request, $id, MetaConversionsService $meta)
    {
        $profile = ResellerStoreProfile::find($id);
        if (!$profile) {
            return $this->failed('Reseller store profile not found', null, 404);
        }
        if (!$this->canManage($request, (int) $profile->reseller_id)) {
            return $this->failed('You can only test your own store', null, 403);
        }

        $code = trim((string) $request->input('test_event_code', ''));
        if ($code === '' || mb_strlen($code) > 50) {
            return $this->failed('Enter the test code from Events Manager → Test events', null, 422);
        }
        if (!$profile->facebook_capi_connected) {
            return $this->failed('Save your Pixel ID and Conversions API access token first', null, 422);
        }

        $result = $meta->sendTest($profile, $code, $request->userAgent(), $request->ip());

        return $result['ok']
            ? $this->success('Test event sent. Check Events Manager → Test events.', $result)
            : $this->failed('Facebook did not accept the test event: ' . $result['error'], $result, 422);
    }

    public function getByReseller(Request $request, $resellerId)
    {
        try {
            $profile = ResellerStoreProfile::where('reseller_id', $resellerId)->first();

            if (!$profile) {
                return $this->failed('Reseller store profile not found', null, 404);
            }

            return $this->success('Reseller store profile fetched successfully', $this->profileFor($request, $profile));
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
