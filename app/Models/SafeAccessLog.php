<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** What an admin did in, or for, a marketer's account: who, when and what was sent. */
class SafeAccessLog extends Model
{
    protected $fillable = ['session_id', 'admin_id', 'user_id', 'action', 'hire_id', 'data'];

    protected $casts = ['data' => 'array'];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** Account numbers are not kept in the log. */
    private const SECRET = ['password', 'password_confirmation', 'account_no', 'route', 'token', 'trx_id'];

    /** A change made through the marketer panel or the admin's own page for this expert. */
    public static function change(Request $request, int $adminId, int $userId, ?int $sessionId = null): void
    {
        $path = preg_replace('~^api/(?:marketer|admin/freelance/experts/\d+/act)/~', '', $request->path());
        $hireId = preg_match('~hires/(\d+)~', $path, $m) ? (int) $m[1] : null;
        $data = [];
        foreach ($request->except(array_keys($request->allFiles())) as $key => $value) {
            $data[$key] = in_array($key, self::SECRET, true) ? '(hidden)' : (is_scalar($value) || $value === null ? mb_substr((string) $value, 0, 200) : mb_substr((string) json_encode($value, JSON_UNESCAPED_UNICODE), 0, 300));
        }
        foreach (array_keys($request->allFiles()) as $key) {
            $data[$key] = '(file)';
        }
        self::create(['session_id' => $sessionId, 'admin_id' => $adminId, 'user_id' => $userId, 'hire_id' => $hireId,
            'action' => mb_substr($request->method() . ' ' . preg_replace('~/\d+~', '', preg_replace('~^freelance/~', '', $path)), 0, 80), 'data' => $data ?: null]);
    }
}
