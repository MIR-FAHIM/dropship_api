<?php

namespace App\Http\Controllers;


use Illuminate\Http\Request;
use App\Models\Notification;
use App\Models\User;
use App\Service\FirebasePushNotificationService;

class NotificationController extends Controller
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

	/** A user reads only their own notifications; admins can read anyone's. */
	private function canAccess(Request $request, $userId): bool
	{
		$viewer = $this->viewer($request);

		return $viewer !== null && ($this->isAdmin($viewer) || (int) $viewer->id === (int) $userId);
	}

	/** ?audience=user (reseller panel: no admin alerts) or ?audience=admin. */
	private function applyAudience($query, Request $request)
	{
		$audience = $request->input('audience');
		if (in_array($audience, ['user', 'admin'], true)) {
			$query->where('audience', $audience);
		}

		return $query;
	}

	/**
	 * GET /notifications
	 * Returns all notifications (paginated)
	 */
	public function getAllNotification(Request $request)
	{
		try {
			$perPage = (int) ($request->get('per_page', 20));
			$notifications = Notification::latest()->paginate($perPage);
			app(\App\Service\AdminNotificationLinks::class)->attach($notifications->getCollection());

			return response()->json([
				'status' => 'success',
				'message' => 'Notifications fetched successfully',
				'data' => $notifications
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'status' => 'failed',
				'message' => 'Something went wrong',
				'errors' => ['error' => $e->getMessage()]
			], 500);
		}
	}

	public function getNotificationByUser(Request $request, $userId)
	{
		try {
			if (!$this->canAccess($request, $userId)) {
				return $this->failed('You can only view your own notifications.', null, 403);
			}

			$query = $this->applyAudience(Notification::where('send_to', $userId), $request);

			if ($request->filled('search')) {
				$search = $request->input('search');
				$query->where(fn ($q) => $q->where('title', 'like', "%{$search}%")->orWhere('subtitle', 'like', "%{$search}%"));
			}

			if ($request->filled('is_seen')) {
				$query->where('is_seen', filter_var($request->is_seen, FILTER_VALIDATE_BOOLEAN));
			}

			if ($request->filled('type')) {
				$query->where('type', $request->type);
			}

			if ($request->filled('module')) {
				$query->where('module', $request->module);
			}

			$baseCountQuery = $this->applyAudience(Notification::where('send_to', $userId), $request);
			$summary = [
				'total_count' => (clone $baseCountQuery)->count(),
				'unread_count' => (clone $baseCountQuery)->where('is_seen', false)->count(),
				'read_count' => (clone $baseCountQuery)->where('is_seen', true)->count(),
			];

			if ($request->filled('all') && (int) $request->get('all') === 1) {
				return $this->success('User notifications fetched successfully', [
					'notifications' => $query->latest()->get(),
					'summary' => $summary,
				]);
			}

			$perPage = (int) ($request->get('per_page', 20));

			return $this->success('User notifications fetched successfully', [
				'notifications' => $query->latest()->paginate($perPage),
				'summary' => $summary,
			]);
		} catch (\Throwable $e) {
			return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
		}
	}

	public function readUnread(Request $request, $id)
	{
		try {
			$validated = $request->validate([
				'is_seen' => ['required', 'boolean'],
				'user_id' => ['nullable', 'integer', 'exists:users,id'],
			]);

			$query = Notification::where('id', $id);

			if (!empty($validated['user_id'])) {
				$query->where('send_to', $validated['user_id']);
			}
			// Only your own notification (admins can change any).
			$viewer = $this->viewer($request);
			if (!$this->isAdmin($viewer)) {
				$query->where('send_to', (int) ($viewer?->id ?? 0));
			}

			$notification = $query->first();

			if (!$notification) {
				return $this->failed('Notification not found', null, 404);
			}

			$notification->is_seen = (bool) $validated['is_seen'];
			$notification->save();

			$message = $notification->is_seen
				? 'Notification marked as read successfully'
				: 'Notification marked as unread successfully';

			return $this->success($message, $notification);
		} catch (\Illuminate\Validation\ValidationException $e) {
			return $this->failed('Validation failed', $e->errors(), 422);
		} catch (\Throwable $e) {
			return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
		}
	}

	public function markAllAsReadByUser(Request $request, $userId)
	{
		try {
			if (!$this->canAccess($request, $userId)) {
				return $this->failed('You can only change your own notifications.', null, 403);
			}

			$updatedCount = $this->applyAudience(Notification::where('send_to', $userId), $request)
				->where('is_seen', false)
				->update(['is_seen' => true]);

			return $this->success('All notifications marked as read successfully', [
				'updated_count' => $updatedCount,
			]);
		} catch (\Throwable $e) {
			return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
		}
	}

	/**
	 * POST /notifications/test-push
	 * Sends a test push notification to a user's registered device token.
	 */
	public function testPushNotification(Request $request, FirebasePushNotificationService $firebasePushNotificationService)
	{
		try {
			$validated = $request->validate([
				'user_id' => ['required', 'integer', 'exists:users,id'],
				'title' => ['required', 'string', 'max:150'],
				'body' => ['required', 'string', 'max:1000'],
				'data' => ['sometimes', 'array'],
			]);

			$user = User::findOrFail($validated['user_id']);
			$result = $firebasePushNotificationService->sendToUser(
				$user,
				$validated['title'],
				$validated['body'],
				$validated['data'] ?? []
			);

			if ($result['success'] ?? false) {
				return $this->success('Push notification sent successfully', [
					'user_id' => $user->id,
					'fcm' => $result,
				]);
			}

			$status = ($result['skipped'] ?? false) ? 422 : 502;
			$message = ($result['reason'] ?? null) === 'missing_device_token'
				? 'This user has no registered device token'
				: 'Push notification could not be sent';

			return $this->failed($message, [
				'user_id' => $user->id,
				'fcm' => $result,
			], $status);
		} catch (\Illuminate\Validation\ValidationException $e) {
			return $this->failed('Validation failed', $e->errors(), 422);
		} catch (\Throwable $e) {
			return $this->failed('Push notification test failed', ['error' => $e->getMessage()], 500);
		}
	}
}
