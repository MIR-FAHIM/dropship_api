<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ActForExpert;
use App\Models\FreelanceHire as Hire;
use App\Models\MarketerProfile;
use App\Models\MarketerService as Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Partner panel → Services: the services a partner offers dropshippers (freelance marketplace).
 * Each one: 16:9 mockup, title, short + long description, ad-account screenshot proof,
 * optional YouTube collaboration video, and its own stats from the hires made for it.
 */
class MarketerServiceController extends Controller
{
    /** GET /marketer/freelance/services */
    public function index(Request $request): JsonResponse
    {
        $services = Service::where('user_id', $request->user()->id)->latest('id')->get();
        $stats = self::statsFor($services->pluck('id')->all());

        return $this->ok('Services', [
            'services' => $services->map(fn (Service $s) => self::present($s, $stats[$s->id] ?? null))->values(),
            'max' => Service::MAX_PER_PARTNER,
            'all_skills' => MarketerProfile::SKILLS,
        ]);
    }

    /** POST /marketer/freelance/services (multipart) */
    public function store(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        if (Service::where('user_id', $userId)->count() >= Service::MAX_PER_PARTNER) {
            return $this->failed('You can add up to ' . Service::MAX_PER_PARTNER . ' services. Delete or edit an old one.', 422);
        }
        try {
            $data = $this->validated($request, true);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        $service = Service::create($this->fields($data) + [
            'user_id' => $userId,
            'cover_image' => $request->file('cover_image')->store("marketer-services/{$userId}", 'public'),
            'proof_image' => $request->hasFile('proof_image')
                ? $request->file('proof_image')->store("marketer-services/{$userId}", 'public') : null,
            'status' => Service::STATUS_ACTIVE,
            'images_status' => 'pending',
        ]);
        $this->askReview($request, $service);

        return $this->ok('Service added', self::present($service->fresh()), 201);
    }

    /** POST /marketer/freelance/services/{id} (multipart; images optional, send to replace) */
    public function update(Request $request, int $id): JsonResponse
    {
        $service = $this->mine($request, $id);
        if (!$service) {
            return $this->failed('Service not found.', 404);
        }
        try {
            $data = $this->validated($request, false);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        $service->fill($this->fields($data));
        $dir = "marketer-services/{$service->user_id}";
        $old = [];
        if ($request->hasFile('cover_image')) {
            $old[] = $service->cover_image;
            $service->cover_image = $request->file('cover_image')->store($dir, 'public');
        }
        if ($request->hasFile('proof_image')) {
            $old[] = $service->proof_image;
            $service->proof_image = $request->file('proof_image')->store($dir, 'public');
        } elseif ($request->boolean('remove_proof_image') && $service->proof_image) {
            $old[] = $service->proof_image;
            $service->proof_image = null;
        }
        // New pictures are checked by an admin first: a name or number inside a picture can not be hidden by code.
        $newPictures = $request->hasFile('cover_image') || $request->hasFile('proof_image');
        if ($newPictures) {
            $service->fill(['images_status' => 'pending', 'images_reject_reason' => null]);
        }
        $service->save();
        if ($newPictures) {
            $this->askReview($request, $service);
        }
        $this->deleteFiles($old);

        return $this->ok('Service updated', self::present($service->fresh(), self::statsFor([$service->id])[$service->id] ?? null));
    }

    /** PATCH /marketer/freelance/services/{id}/status  {status: active|paused} */
    public function setStatus(Request $request, int $id): JsonResponse
    {
        $service = $this->mine($request, $id);
        if (!$service) {
            return $this->failed('Service not found.', 404);
        }
        try {
            $data = $request->validate(['status' => ['required', Rule::in([Service::STATUS_ACTIVE, Service::STATUS_PAUSED])]]);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $service->update(['status' => $data['status']]);

        return $this->ok($data['status'] === Service::STATUS_ACTIVE ? 'Service is live' : 'Service paused', self::present($service->fresh()));
    }

    /** DELETE /marketer/freelance/services/{id} — only while no dropshipper has hired for it (else pause it). */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $service = $this->mine($request, $id);
        if (!$service) {
            return $this->failed('Service not found.', 404);
        }
        if (Hire::where('service_id', $service->id)->exists()) {
            return $this->failed('This service already has hire requests, so it keeps its history. Pause it instead.', 422);
        }
        $files = [$service->cover_image, $service->proof_image];
        $service->delete();
        $this->deleteFiles($files);

        return $this->ok('Service deleted');
    }

    /* ----------------------------------------------------------------- */

    /** One service for the partner who made it. Dropshippers get less: see FreelanceController::serviceForDropshipper. */
    public static function present(Service $s, ?array $stats = null): array
    {
        return [
            'id' => $s->id,
            'skill' => $s->skill,
            'title' => $s->title,
            'short_description' => $s->short_description,
            'description' => $s->description,
            'cover_image' => $s->cover_image,
            'proof_image' => $s->proof_image,
            'youtube_url' => $s->youtube_url,
            'youtube_id' => $s->youtube_id,
            'price_from' => $s->price_from,
            'delivery_days' => $s->delivery_days,
            'status' => $s->status,
            'images_status' => $s->images_status,
            'images_reject_reason' => $s->images_reject_reason,
            'created_at' => $s->created_at,
            'updated_at' => $s->updated_at,
            'stats' => $stats ?? self::emptyStats(),
        ];
    }

    /** Per service: dropshippers served, completed jobs, average rating — one query. */
    public static function statsFor(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        // A job that someone else did says nothing about this service.
        return Hire::whereIn('service_id', $ids)->whereNull('requested_expert_id')
            ->selectRaw("service_id,
                COUNT(DISTINCT CASE WHEN status IN ('active', 'completed') THEN dropshipper_id END) AS clients_served,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
                AVG(rating) AS avg_rating, COUNT(rating) AS reviews")
            ->groupBy('service_id')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->service_id => [
                'clients_served' => (int) $r->clients_served,
                'completed' => (int) $r->completed,
                'active' => (int) $r->active,
                'avg_rating' => $r->avg_rating !== null ? round((float) $r->avg_rating, 1) : null,
                'reviews' => (int) $r->reviews,
            ]])->all();
    }

    public static function emptyStats(): array
    {
        return ['clients_served' => 0, 'completed' => 0, 'active' => 0, 'avg_rating' => null, 'reviews' => 0];
    }

    private function validated(Request $request, bool $creating): array
    {
        $image = ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'];
        $data = $request->validate([
            'skill' => ['nullable', Rule::in(MarketerProfile::SKILLS)],
            'title' => ['required', 'string', 'min:4', 'max:120'],
            'short_description' => ['required', 'string', 'min:10', 'max:200'],
            'description' => ['required', 'string', 'min:30', 'max:5000'],
            'cover_image' => [$creating ? 'required' : 'nullable', ...$image],
            'proof_image' => ['nullable', ...$image],
            'youtube_url' => ['nullable', 'string', 'max:255'],
            'price_from' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'delivery_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ], [
            'cover_image.required' => 'Add a 16:9 mockup image for the service.',
        ]);

        $url = trim((string) ($data['youtube_url'] ?? ''));
        if ($url !== '' && !Service::youtubeId($url)) {
            throw ValidationException::withMessages(['youtube_url' => ['Paste a YouTube video link (youtube.com or youtu.be).']]);
        }
        $data['youtube_url'] = $url !== '' ? $url : null;

        return $data;
    }

    private function fields(array $data): array
    {
        return [
            'skill' => $data['skill'] ?? null,
            'title' => trim($data['title']),
            'short_description' => trim($data['short_description']),
            'description' => trim($data['description']),
            'youtube_url' => $data['youtube_url'],
            'price_from' => isset($data['price_from']) && $data['price_from'] !== '' ? round((float) $data['price_from'], 2) : null,
            'delivery_days' => isset($data['delivery_days']) && $data['delivery_days'] !== '' ? (int) $data['delivery_days'] : null,
        ];
    }

    private function askReview(Request $request, Service $service): void
    {
        if (ActForExpert::admin()) {
            return; // an admin did it
        }
        $u = $request->user();
        app(\App\Service\NotificationService::class)->createAdminNotifications([
            'title' => 'Service pictures to check', 'subtitle' => ($u->business_name ?: $u->name) . ": {$service->title}", 'created_by' => $u->id,
            'is_seen' => false, 'type' => 'freelance', 'is_active' => true, 'image' => null, 'module' => 'freelance',
        ]);
    }

    private function mine(Request $request, int $id): ?Service
    {
        return Service::where('user_id', $request->user()->id)->find($id);
    }

    private function deleteFiles(array $paths): void
    {
        $paths = array_values(array_filter($paths));
        if ($paths) {
            Storage::disk('public')->delete($paths);
        }
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
