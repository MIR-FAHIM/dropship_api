<?php

namespace App\Http\Middleware;

use App\Models\PaymentErrorLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records every failed wallet recharge / order advance payment request (HTTP 4xx/5xx) in
 * payment_error_logs, with the exact message the user saw. Usage on a route:
 *   ->middleware('log.payment:recharge_request')
 * Logging never changes or breaks the response.
 */
class LogPaymentErrors
{
    private const SECRET_FIELDS = ['password', 'password_confirmation', 'current_password', 'token', 'otp'];

    public function handle(Request $request, Closure $next, string $context = 'payment'): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->record($request, $context, 500, $e->getMessage(), null, 'critical');
            throw $e;
        }

        $status = $response->getStatusCode();
        // Checkout fails for many reasons; only those carrying an advance payment are payment errors.
        if ($status >= 400 && ($context !== 'checkout_advance' || $this->hasAdvance($request))) {
            $body = json_decode((string) $response->getContent(), true);
            $message = is_array($body) ? (string) ($body['message'] ?? '') : '';
            $errors = is_array($body) ? ($body['errors'] ?? null) : null;
            if (($message === '' || $message === 'Validation failed') && is_array($errors)) {
                $first = collect($errors)->flatten()->first();
                $message = trim(($message ? $message . ': ' : '') . (string) $first);
            }
            $this->record($request, $context, $status, $message ?: "HTTP {$status}", $errors, $status >= 500 ? 'critical' : 'error');
        }

        return $response;
    }

    private function hasAdvance(Request $request): bool
    {
        return $request->filled('advance_trx_id')
            || filter_var($request->input('pay_from_wallet', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function record(Request $request, string $context, int $status, string $message, $errors, string $level): void
    {
        try {
            $route = $request->route();
            $routeId = $route ? (int) ($route->parameter('id') ?? 0) : 0;
            $isTopupRoute = str_starts_with($context, 'recharge_') && $context !== 'recharge_request';

            PaymentErrorLog::create([
                'user_id' => $request->user()?->id ?: ($request->input('user_id') ? (int) $request->input('user_id') : null),
                'context' => mb_substr($context, 0, 40),
                'level' => $level,
                'status_code' => $status,
                'message' => mb_substr($message, 0, 5000),
                'errors' => $errors ? mb_substr(json_encode($errors, JSON_UNESCAPED_UNICODE), 0, 5000) : null,
                'order_id' => !$isTopupRoute && $routeId ? $routeId : ($request->input('order_id') ? (int) $request->input('order_id') : null),
                'topup_id' => $isTopupRoute && $routeId ? $routeId : null,
                'trx_id' => mb_substr((string) ($request->input('trx_id') ?? $request->input('advance_trx_id') ?? ''), 0, 100) ?: null,
                'amount' => is_numeric($request->input('amount') ?? $request->input('advance_amount')) ? (float) ($request->input('amount') ?? $request->input('advance_amount')) : null,
                'payment_method' => mb_substr((string) ($request->input('payment_method') ?? $request->input('advance_payment_method') ?? ''), 0, 50) ?: null,
                'url' => mb_substr($request->fullUrl(), 0, 1000),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'request_data' => json_encode($request->except(self::SECRET_FIELDS), JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // never break the payment response because logging failed
        }
    }
}
