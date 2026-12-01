<?php

namespace App\Service;

use App\Models\RegistrationErrorLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes a row to the admin "Registration" error log (registration_error_logs).
 * Passwords are never stored; uploaded files are recorded as name/size/type only.
 * Logging never breaks the sign-up itself.
 */
class RegistrationErrorLogger
{
    private const SECRET_FIELDS = ['password', 'password_confirmation', 'current_password', 'token', 'otp'];

    /** @return int|null the log row id, used as the "reference" shown to the user */
    public static function log(
        Request $request,
        string $message,
        ?User $user = null,
        string $level = 'error',
        ?Throwable $exception = null
    ): ?int {
        try {
            $logMessage = $message;
            if ($exception instanceof ValidationException) {
                $logMessage .= ' | Errors: ' . json_encode($exception->errors(), JSON_UNESCAPED_UNICODE);
            } elseif ($exception) {
                $logMessage .= ' | ' . get_class($exception) . ': ' . $exception->getMessage();
            }

            return RegistrationErrorLog::create([
                'user_id' => $user?->id,
                'level' => $level,
                'message' => mb_substr($logMessage, 0, 60000),
                'file' => $exception?->getFile(),
                'line' => $exception?->getLine(),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'request_data' => json_encode(self::safePayload($request), JSON_UNESCAPED_UNICODE),
                'stack_trace' => $exception && ! $exception instanceof ValidationException ? $exception->getTraceAsString() : null,
                'created_at' => now(),
            ])->id;
        } catch (Throwable) {
            return null;
        }
    }

    private static function safePayload(Request $request): array
    {
        $payload = $request->except(self::SECRET_FIELDS);
        foreach ($request->allFiles() as $field => $file) {
            $payload[$field] = $file instanceof UploadedFile ? [
                'file' => $file->getClientOriginalName(),
                'size_kb' => $file->isValid() ? round($file->getSize() / 1024) : null,
                'type' => $file->getClientMimeType(),
                'upload_error' => $file->isValid() ? null : $file->getErrorMessage(),
            ] : '[files]';
        }

        return $payload;
    }
}
