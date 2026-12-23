<?php

namespace App\Service\Connector;

use App\Models\ConnectorAdmin;
use App\Models\User;
use Illuminate\Http\Request;

/** The two Claude connectors. Same sign-in code, but separate addresses, keys, people and tools. */
enum ConnectorAudience: string
{
    case Dropshipper = 'dropshipper';
    case Admin = 'admin';

    public static function of(Request $request): self
    {
        return preg_match('#(^|/)mcp-admin(/|$)#', (string) $request->route()?->uri()) ? self::Admin : self::Dropshipper;
    }

    public function resourceUrl(): string
    {
        return url($this === self::Admin ? 'api/mcp-admin' : 'api/mcp');
    }

    public function mayConnect(?User $user): bool
    {
        return match ($this) {
            self::Dropshipper => $user && $user->user_type === 'dropshipper' && $user->banned === 0,
            // An active admin who was also put on the list on the server.
            self::Admin => $user && $user->canManagePlatformAccounts() && ConnectorAdmin::where('user_id', $user->id)->exists(),
        };
    }

    /** Days without use after which the connection ends. */
    public function idleDays(): int
    {
        return $this === self::Admin ? 14 : 90;
    }

    /** Days after which a new sign-in is needed even when it is used every day. */
    public function maxDays(): ?int
    {
        return $this === self::Admin ? 90 : null;
    }

    public function callsPerMinute(): int
    {
        return $this === self::Admin ? 30 : 60;
    }
}
