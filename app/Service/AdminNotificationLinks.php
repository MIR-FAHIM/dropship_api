<?php

namespace App\Service;

use App\Models\EcommerceWebsiteLead;
use App\Models\LandingPageOrder;
use App\Models\Notification;
use App\Models\NursingCase;
use App\Models\Order;
use App\Models\OrderSettlement;
use App\Models\PartnerProductRequirement;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Collection;

/**
 * The admin panel page that shows what a notification is about.
 *
 * Worked out when the list is read, so old notifications open the right page too. A saved admin
 * link wins; otherwise the order number, request number or Trx ID in the text is used, then the
 * person who caused it. Null when there is nothing to open.
 */
class AdminNotificationLinks
{
    private const ORDER = '/ORD-[A-Z0-9-]*[A-Z0-9]/';

    /** order number => order id */
    private Collection $orders;

    /** user id => user */
    private Collection $users;

    /** user id => vendor id */
    private Collection $vendors;

    /** Adds `admin_link` to each notification. */
    public function attach(Collection $notifications): void
    {
        $numbers = $notifications->map(fn (Notification $n) => $this->orderNumber($n))->filter()->unique()->values();
        $this->orders = $numbers->isEmpty() ? collect() : Order::whereIn('order_number', $numbers)->pluck('id', 'order_number');

        $ids = $notifications->pluck('created_by')->merge($notifications->pluck('send_to'))->filter()->unique()->values();
        $this->users = User::whereIn('id', $ids)->get(['id', 'user_type', 'role'])->keyBy('id');
        $this->vendors = Vendor::whereIn('user_id', $ids)->pluck('id', 'user_id');

        // Every admin gets a copy of the same alert: look each one up once.
        $found = [];
        foreach ($notifications as $n) {
            $key = md5(json_encode([$n->audience, $n->audience === 'admin' ? 0 : $n->send_to, $n->created_by, $n->title, $n->subtitle, $n->link, (string) $n->created_at]));
            if (!array_key_exists($key, $found)) {
                $found[$key] = $this->resolve($n);
            }
            $n->setAttribute('admin_link', $found[$key]);
        }
    }

    private function resolve(Notification $n): ?string
    {
        $link = (string) $n->link;
        if (str_starts_with($link, '/admin-panel/')) {
            return $link;
        }

        return $n->audience === 'admin' ? $this->forAdminAlert($n) : $this->forUserMessage($n, $link);
    }

    private function forAdminAlert(Notification $n): ?string
    {
        $text = (string) $n->subtitle;
        $by = $n->created_by ? (int) $n->created_by : null;

        // A recharge names the order it is for, but the admin has to check the recharge.
        if ($n->module === 'wallet' || $n->title === 'Recharge to verify') {
            $trx = preg_match('/Trx:? ([^\s)]+)/', $text, $m) ? rtrim($m[1], '.') : null;

            return '/admin-panel/wallet-topups' . ($trx ? '?search=' . rawurlencode($trx) : '');
        }

        return match ($n->module) {
            'withdraw' => '/admin-panel/all-withdraw-requests' . (preg_match('/request #(\d+)/', $text, $m) ? "?open={$m[1]}" : ''),
            'settlement' => $this->settlement($n, $text),
            'landing_page_order' => $this->order($n) ?? $this->landingOrder($text) ?? $this->person($by),
            'support_ticket' => $this->page('support-tickets', $this->latestOf(SupportTicket::where('user_id', $by), $n)),
            'nursing' => $this->page('nursing', $by ? NursingCase::where('user_id', $by)->value('id') : null),
            'partner_sourcing' => $this->page('sourcing-requests', $this->latestOf(PartnerProductRequirement::where('partner_id', $by), $n)),
            'ecommerce_website_lead' => $this->page('leads/ecommerce', $this->latestOf(EcommerceWebsiteLead::where('user_id', $by), $n)),
            // Jobs carry their own link; the rest is an expert to verify or pictures to check.
            'freelance' => '/admin-panel/freelance?tab=freelancers' . ($by ? "&expert={$by}" : ''),
            default => $this->order($n) ?? $this->person($by),
        };
    }

    /** A message to a dropshipper, vendor or marketer: what it is about, else that person. */
    private function forUserMessage(Notification $n, string $link): ?string
    {
        if (preg_match('#^/app/productdetails/(\d+)#', $link, $m)) {
            return "/admin-panel/products/{$m[1]}";
        }
        if (preg_match('#^/(?:app/my-hires|marketer-panel/freelance)\?open=(\d+)#', $link, $m)) {
            return "/admin-panel/freelance?open={$m[1]}";
        }
        if ($n->module === 'task') {
            return '/admin-panel/tasks';
        }

        return $this->order($n) ?? $this->person($n->send_to ? (int) $n->send_to : null);
    }

    private function orderNumber(Notification $n): ?string
    {
        return preg_match(self::ORDER, "{$n->title} {$n->subtitle}", $m) ? $m[0] : null;
    }

    private function order(Notification $n): ?string
    {
        $id = $this->orders[$this->orderNumber($n) ?? ''] ?? null;

        return $id ? "/admin-panel/orders/{$id}" : null;
    }

    private function settlement(Notification $n, string $text): string
    {
        $orderId = preg_match('/Settlement #(\d+)/', $text, $m)
            ? OrderSettlement::whereKey($m[1])->value('order_id')
            : ($this->orders[$this->orderNumber($n) ?? ''] ?? null);

        return '/admin-panel/settlement-orders' . ($orderId ? "/{$orderId}" : '');
    }

    /** A landing page order that became a normal order since the alert. */
    private function landingOrder(string $text): ?string
    {
        if (!preg_match('/^(?:Landing o|O)rder (\S+)/', $text, $m)) {
            return null;
        }
        $orderId = LandingPageOrder::where('tracking_code', $m[1])->value('order_id');

        return $orderId ? "/admin-panel/orders/{$orderId}" : null;
    }

    /** The person's newest record at the time of the alert. */
    private function latestOf($query, Notification $n): ?int
    {
        return $n->created_by
            ? $query->where('created_at', '<=', $n->created_at->copy()->addMinute())->latest('id')->value('id')
            : null;
    }

    private function page(string $path, ?int $openId): string
    {
        return "/admin-panel/{$path}" . ($openId ? "?open={$openId}" : '');
    }

    private function person(?int $id): ?string
    {
        $user = $id ? $this->users->get($id) : null;

        return match (strtolower((string) $user?->user_type)) {
            'dropshipper' => "/admin-panel/dropshippers/{$id}",
            'marketer' => "/admin-panel/marketers/{$id}",
            'vendor', 'supplier' => isset($this->vendors[$id]) ? "/admin-panel/vendors/{$this->vendors[$id]}" : null,
            default => null,
        };
    }
}
