<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Service\ActivityEventService;
use App\Service\Connector\ConnectorAuthService;
use App\Service\Connector\ConnectorTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The address Claude talks to (Model Context Protocol, one JSON-RPC message per POST, plain JSON answers).
 * Read-only: the tools are in ConnectorTools, the sign-in in ConnectorOAuthController.
 */
class McpController extends Controller
{
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const CALLS_PER_MINUTE = 60;

    public function handle(Request $request, ConnectorAuthService $auth, ConnectorTools $tools, ActivityEventService $activity): Response
    {
        // Browser pages of other sites may not call this address.
        $origin = $request->headers->get('Origin');
        if ($origin && !preg_match('#^(https://(claude\.ai|claude\.com)|http://(localhost|127\.0\.0\.1)(:\d+)?)$#D', $origin)) {
            return response()->json(['error' => 'Origin not allowed'], 403);
        }

        $grant = $auth->resolve($request->bearerToken());
        if (!$grant) {
            $challenge = 'Bearer resource_metadata="' . ConnectorAuthService::resourceUrl() . '/.well-known/oauth-protected-resource", scope="' . ConnectorAuthService::SCOPE . '"'
                . ($request->bearerToken() ? ', error="invalid_token"' : '');

            return response()->json(['error' => 'Sign in to ResellerBrain first'], 401, ['WWW-Authenticate' => $challenge]);
        }
        if (!$request->isMethod('post')) {
            return response()->json(['error' => 'Use POST'], 405, ['Allow' => 'POST']);
        }
        $version = $request->headers->get('MCP-Protocol-Version');
        if ($version && !in_array($version, self::VERSIONS, true)) {
            return response()->json(['error' => 'Unsupported MCP-Protocol-Version'], 400);
        }

        $message = json_decode($request->getContent(), true);
        if (!is_array($message)) {
            return $this->error(null, -32700, 'The message is not valid JSON', 400);
        }
        if (array_is_list($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error(null, -32600, 'Send one JSON-RPC 2.0 message', 400);
        }
        $id = $message['id'] ?? null;
        if (!is_string($message['method'] ?? null) || $id === null) {
            return response('', 202); // a notification or an answer: nothing to say back
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($message['method']) {
            'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'resellerbrain', 'title' => 'ResellerBrain', 'version' => '1.0.0'],
                'instructions' => 'ResellerBrain is a dropshipping platform in Bangladesh. These tools read the product catalogue and the signed-in dropshipper\'s own orders and wallet. '
                    . 'Money is in Bangladeshi taka (৳) and times are Bangladesh time. Nothing can be ordered, paid or changed from here; that is done on resellerbrain.com.',
            ]),
            'ping' => $this->result($id, (object) []),
            'tools/list' => $this->result($id, ['tools' => $tools->definitions()]),
            'tools/call' => $this->call($id, $params, $grant->id, $grant->user, $tools, $activity),
            default => $this->error($id, -32601, 'Method not found'),
        };
    }

    private function call(mixed $id, array $params, int $grantId, User $user, ConnectorTools $tools, ActivityEventService $activity): Response
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || !$tools->has($name)) {
            return $this->error($id, -32602, 'Unknown tool');
        }
        $key = "connector-calls:{$grantId}";
        if (RateLimiter::tooManyAttempts($key, self::CALLS_PER_MINUTE)) {
            return $this->toolError($id, 'Too many requests. Wait a minute and try again.');
        }
        RateLimiter::hit($key, 60);

        try {
            $data = $tools->run($name, is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $user);
        } catch (ValidationException $e) {
            return $this->toolError($id, implode(' ', $e->validator->errors()->all()));
        } catch (\Throwable $e) {
            report($e);

            return $this->toolError($id, 'ResellerBrain could not load this right now. Try again in a moment.');
        }

        $activity->recordOncePerDay($user, 'claude.used');

        return is_string($data)
            ? $this->toolError($id, $data)
            : $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]], 'isError' => false]);
    }

    private function toolError(mixed $id, string $text): Response
    {
        return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]);
    }

    private function result(mixed $id, mixed $result): Response
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function error(mixed $id, int $code, string $message, int $status = 200): Response
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
