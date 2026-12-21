<?php

namespace App\Http\Controllers;

use App\Models\DropshipperRemoval;
use App\Models\User;
use App\Service\DropshipperRemovalService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Admin → Dropshippers → Remove (see DropshipperRemovalService). */
class DropshipperRemovalController extends Controller
{
    public function __construct(private readonly DropshipperRemovalService $service)
    {
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }

    /** GET /users/dropshippers/{id}/removal-check */
    public function check(int $id)
    {
        $user = User::find($id);
        if (!$user) {
            return $this->failed('Dropshipper not found', null, 404);
        }
        try {
            return $this->success('Removal check', $this->service->check($user));
        } catch (InvalidArgumentException $e) {
            return $this->failed($e->getMessage(), null, 422);
        }
    }

    /** POST /users/dropshippers/{id}/remove  {confirm_text, reason} */
    public function remove(Request $request, int $id)
    {
        try {
            $data = $request->validate([
                'confirm_text' => ['required', 'string', 'max:50'],
                'reason' => ['required', 'string', 'min:5', 'max:500'],
            ]);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        $user = User::find($id);
        if (!$user) {
            return $this->failed('Dropshipper not found', null, 404);
        }

        $admin = $request->user() ?: $request->attributes->get('api_user');
        try {
            $log = $this->service->remove($user, $data['confirm_text'], $data['reason'], $admin?->id);
        } catch (InvalidArgumentException $e) {
            return $this->failed($e->getMessage(), null, 422);
        }

        $message = $log->mode === DropshipperRemoval::MODE_DELETED
            ? 'Dropshipper deleted entirely.'
            : 'Dropshipper account closed. Orders and money history are kept.';

        return $this->success($message, $log);
    }

    /** GET /users/dropshippers/removals — the audit log. */
    public function index(Request $request)
    {
        $rows = DropshipperRemoval::with('remover:id,name')->latest()->paginate((int) $request->get('per_page', 20));

        return $this->success('Dropshipper removals', $rows);
    }
}
