<?php

namespace App\Service\Connector;

use App\Models\DocumentKyc;
use App\Models\FreelanceHire;
use App\Models\Lead;
use App\Models\MarketerClient;
use App\Models\MarketerProfile;
use App\Models\MarketerService;
use App\Models\Order;
use App\Models\PartnerProductRequirement;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Service\MarketerCommissionService;
use Illuminate\Support\Carbon;

/**
 * Admin look-ups about people: WhatsApp chats, leads, support tickets, KYC and marketers. Everything typed by a person
 * goes through PrivateText. Reading a chat here does not mark it as read. KYC files, file names and paths never leave.
 */
trait AdminPeopleTools
{
    private function peopleTools(array $page, array $pageRule): array
    {
        $search = fn (string $what) => ['type' => 'string', 'description' => $what];
        $id = fn (string $what) => ['type' => 'integer', 'minimum' => 1, 'description' => $what];
        $choice = fn (array $values, string $what = '') => array_filter(['type' => 'string', 'enum' => $values, 'description' => $what]);
        $text = ['nullable', 'string', 'max:100'];

        return [
            'list_whatsapp_chats' => [
                'method' => 'listWhatsappChats',
                'title' => 'List WhatsApp chats',
                'description' => 'WhatsApp conversations of the admin panel, latest first, with who it is, the last message and whether they wait for a reply. Phone numbers are not included.',
                'properties' => [
                    'status' => $choice(WaConversation::STATUSES, 'Default: both.'),
                    'contact_type' => $choice(WaConversation::TYPES),
                    'waiting_for_reply' => ['type' => 'boolean', 'description' => 'Only chats where the last message is from the contact.'],
                    'search' => $search('Contact name, or words from a message.'),
                    'page' => $page,
                ],
                'rules' => [
                    'status' => ['nullable', 'in:' . implode(',', WaConversation::STATUSES)],
                    'contact_type' => ['nullable', 'in:' . implode(',', WaConversation::TYPES)],
                    'waiting_for_reply' => ['nullable', 'boolean'],
                    'search' => $text,
                ] + $pageRule,
            ],
            'read_whatsapp_chat' => [
                'method' => 'readWhatsappChat',
                'title' => 'Read one WhatsApp chat',
                'description' => 'Messages of one conversation, page 1 is the newest. Photos and files are only named by their kind. Does not mark the chat as read.',
                'properties' => ['chat_id' => $id('id from list_whatsapp_chats.'), 'page' => $page],
                'required' => ['chat_id'],
                'rules' => ['chat_id' => ['required', 'integer', 'min:1']] + $pageRule,
            ],
            'list_leads' => [
                'method' => 'listLeads',
                'title' => 'List leads',
                'description' => 'Leads with status, follow-up tag, note, next call and who is responsible, plus how many leads each status has. Phone numbers are not included.',
                'properties' => [
                    'status' => $choice(Lead::STATUSES),
                    'followup_tag' => $choice(Lead::FOLLOWUP_TAGS),
                    'role' => $search('For example dropshipper or supplier.'),
                    'call_due' => ['type' => 'boolean', 'description' => 'Only open leads whose next call is today or late.'],
                    'search' => $search('Name, or words from the note.'),
                    'page' => $page,
                ],
                'rules' => [
                    'status' => ['nullable', 'in:' . implode(',', Lead::STATUSES)],
                    'followup_tag' => ['nullable', 'in:' . implode(',', Lead::FOLLOWUP_TAGS)],
                    'role' => $text,
                    'call_due' => ['nullable', 'boolean'],
                    'search' => $text,
                ] + $pageRule,
            ],
            'get_lead' => [
                'method' => 'getLead',
                'title' => 'Get one lead',
                'description' => 'One lead with its latest 50 calls, messages, notes and status changes.',
                'properties' => ['lead_id' => $id('id from list_leads.')],
                'required' => ['lead_id'],
                'rules' => ['lead_id' => ['required', 'integer', 'min:1']],
            ],
            'list_support_tickets' => [
                'method' => 'listSupportTickets',
                'title' => 'List support tickets',
                'description' => 'Support tickets with the question, who asked, the order and the admin\'s note, plus how many tickets each status has.',
                'properties' => [
                    'status' => $search('For example open, resolved or closed.'),
                    'search' => $search('Words from the title or text, or the person\'s name.'),
                    'page' => $page,
                ],
                'rules' => ['status' => ['nullable', 'string', 'max:50'], 'search' => $text] + $pageRule,
            ],
            'list_kyc' => [
                'method' => 'listKyc',
                'title' => 'List KYC checks',
                'description' => 'KYC documents by person: which kind, status, dates and the note. The documents themselves and the numbers on them are not included; open those in the admin panel.',
                'properties' => [
                    'status' => $choice(['pending', 'submitted', 'approved', 'rejected'], 'submitted and pending wait for a check.'),
                    'search' => $search('The person\'s name.'),
                    'page' => $page,
                ],
                'rules' => ['status' => ['nullable', 'in:pending,submitted,approved,rejected'], 'search' => $text] + $pageRule,
            ],
            'list_marketers' => [
                'method' => 'listMarketers',
                'title' => 'List marketers',
                'description' => 'Marketers with application status, level, number of clients, commission rate, commission earned and paid, and what the admin will give them.',
                'properties' => [
                    'status' => $choice(['active', 'inactive', 'pending', 'rejected'], 'pending waits for the admin\'s approval.'),
                    'search' => $search('Name or business name.'),
                    'page' => $page,
                ],
                'rules' => ['status' => ['nullable', 'in:active,inactive,pending,rejected'], 'search' => $text] + $pageRule,
            ],
            'get_marketer' => [
                'method' => 'getMarketer',
                'title' => 'Get one marketer',
                'description' => 'One marketer with their clients and those clients\' orders, services, sourcing requests and hires; which papers (NID and others) are checked, given or missing, badges, price, and what admins did in their account. Their ad jobs: list_ad_jobs.',
                'properties' => ['marketer_id' => $id('id from list_marketers.')],
                'required' => ['marketer_id'],
                'rules' => ['marketer_id' => ['required', 'integer', 'min:1']],
            ],
        ];
    }

    // --- WhatsApp ---

    private function listWhatsappChats(array $input): array
    {
        $query = WaConversation::with('user:id,name,user_type');
        if (isset($input['status'])) {
            $query->where('status', $input['status']);
        }
        if (isset($input['contact_type'])) {
            $query->where('contact_type', $input['contact_type']);
        }
        if (!empty($input['waiting_for_reply'])) {
            $query->where('last_direction', 'in');
        }
        if (isset($input['search'])) {
            $like = $this->like($input['search']);
            $query->where(fn ($q) => $q->where('profile_name', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like))
                ->orWhereHas('messages', fn ($m) => $m->where('body', 'like', $like)));
        }
        $found = $query->orderByDesc('last_message_at')->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return [
            'open_chats' => WaConversation::where('status', 'open')->count(),
            'open_chats_waiting_for_reply' => WaConversation::where('status', 'open')->where('last_direction', 'in')->count(),
        ] + $this->pageOf($found) + ['chats' => $found->getCollection()->map(fn (WaConversation $c) => $this->chatLine($c))->all()];
    }

    private function readWhatsappChat(array $input): array|string
    {
        $chat = WaConversation::with('user:id,name,user_type')->find($input['chat_id']);
        if (!$chat) {
            return 'There is no such chat. Use list_whatsapp_chats to find it.';
        }
        $found = WaMessage::with('sender:id,name')->where('conversation_id', $chat->id)->orderByDesc('sent_at')->orderByDesc('id')
            ->paginate(self::LIST_LIMIT, ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['chat' => $this->chatLine($chat)] + $this->pageOf($found) + ['messages_oldest_first' => $found->getCollection()->reverse()->values()->map(fn (WaMessage $m) => array_filter([
            'at' => $this->time($m->sent_at ?? $m->created_at),
            'from' => $m->direction === 'in' ? 'contact' : ($m->sender ? 'us: ' . PrivateText::clean($m->sender->name) : 'us'),
            'kind' => $m->type === 'text' ? null : $m->type,
            'text' => in_array($m->type, ['location', 'contacts'], true) ? null : PrivateText::clean($m->body),
            'status' => $m->status === 'failed' ? 'failed' : null,
        ]))->all()];
    }

    private function chatLine(WaConversation $c): array
    {
        return [
            'id' => $c->id,
            'name' => PrivateText::clean($c->user?->name ?: $c->profile_name),
            'contact_type' => $c->contact_type,
            'account' => $c->user ? ['id' => $c->user->id, 'type' => $c->user->user_type] : null,
            'status' => $c->status,
            'unread' => $c->unread_count,
            'last_message' => PrivateText::clean($c->last_message_preview),
            'last_message_from' => $c->last_direction === 'in' ? 'contact' : 'us',
            'last_message_at' => $this->time($c->last_message_at),
        ];
    }

    // --- Leads ---

    private function listLeads(array $input): array
    {
        $query = Lead::with(['productTag:id,name', 'assignee:id,name']);
        foreach (['status', 'followup_tag', 'role'] as $field) {
            if (isset($input[$field])) {
                $query->where($field, $input[$field]);
            }
        }
        $endOfToday = Carbon::now(self::TIMEZONE)->endOfDay()->utc();
        $due = fn ($q) => $q->whereIn('status', ['new', 'contacted'])->whereNotNull('next_call_at')->where('next_call_at', '<=', $endOfToday);
        if (!empty($input['call_due'])) {
            $due($query);
        }
        if (isset($input['search'])) {
            $like = $this->like($input['search']);
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('note', 'like', $like));
        }
        $found = $query->latest()->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return [
            'all_leads_by_status' => $this->countBy(Lead::query(), 'status'),
            'calls_due_today_or_late' => $due(Lead::query())->count(),
        ] + $this->pageOf($found) + ['leads' => $found->getCollection()->map(fn (Lead $l) => $this->leadLine($l))->all()];
    }

    private function getLead(array $input): array|string
    {
        $lead = Lead::with(['productTag:id,name', 'assignee:id,name'])->find($input['lead_id']);
        if (!$lead) {
            return 'There is no such lead. Use list_leads to find it.';
        }

        return $this->leadLine($lead) + ['history_latest_first' => $lead->activities()->with('admin:id,name')->limit(self::LIST_LIMIT)->get()->map(fn ($a) => array_filter([
            'at' => $this->time($a->created_at),
            'what' => str_replace('_', ' ', $a->type),
            'by' => PrivateText::clean($a->admin?->name),
            'from' => PrivateText::clean($a->from_value),
            'to' => PrivateText::clean($a->to_value),
            'note' => PrivateText::clean($a->note),
        ]))->all()];
    }

    private function leadLine(Lead $l): array
    {
        return [
            'id' => $l->id,
            'name' => PrivateText::clean($l->name),
            'role' => $l->role,
            'status' => $l->status,
            'followup_tag' => $l->followup_tag,
            'source' => $l->source,
            'why_inactive' => $l->inactive_reason,
            'product_interest' => $l->productTag?->name,
            'note' => PrivateText::clean($l->note),
            'dropshipper_id' => $l->user_id,
            'responsible' => PrivateText::clean($l->assignee?->name),
            'next_call' => $this->time($l->next_call_at),
            'last_contacted' => $this->time($l->last_contacted_at),
            'added' => $this->time($l->created_at),
        ];
    }

    // --- Support tickets and KYC ---

    private function listSupportTickets(array $input): array
    {
        $query = SupportTicket::with(['user:id,name,user_type', 'order:id,order_number']);
        if (isset($input['status'])) {
            $query->whereRaw('LOWER(status) = ?', [mb_strtolower(trim($input['status']))]);
        }
        if (isset($input['search'])) {
            $like = $this->like($input['search']);
            $query->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('description', 'like', $like)->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)));
        }
        $found = $query->latest()->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['all_tickets_by_status' => $this->countBy(SupportTicket::query(), 'status')] + $this->pageOf($found) + ['tickets' => $found->getCollection()->map(fn (SupportTicket $t) => [
            'id' => $t->id,
            'status' => $t->status,
            'about' => PrivateText::clean($t->support_type),
            'title' => PrivateText::clean($t->title),
            'text' => PrivateText::clean($t->description),
            'has_picture' => (bool) $t->image_id,
            'from' => $this->person($t->user),
            'order_number' => $t->order?->order_number,
            'admin_note' => PrivateText::clean($t->admin_note),
            'opened' => $this->time($t->created_at),
            'last_change' => $this->time($t->updated_at),
        ])->all()];
    }

    private function listKyc(array $input): array
    {
        // Only these columns are read: not the file, its path or its name.
        $query = DocumentKyc::select(['id', 'user_id', 'type', 'status', 'note', 'created_at', 'updated_at'])
            ->selectRaw("CASE WHEN document_file_path IS NULL OR document_file_path = '' THEN 0 ELSE 1 END as has_file")->with('user:id,name,user_type');
        if (isset($input['status'])) {
            $query->where('status', $input['status']);
        }
        if (isset($input['search'])) {
            $query->whereHas('user', fn ($u) => $u->where('name', 'like', $this->like($input['search'])));
        }
        $found = $query->latest('updated_at')->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return ['all_documents_by_status' => $this->countBy(DocumentKyc::query(), 'status')] + $this->pageOf($found) + ['documents' => $found->getCollection()->map(fn (DocumentKyc $d) => [
            'person' => $this->person($d->user),
            'kind' => PrivateText::clean(str_replace('_', ' ', (string) $d->type)),
            'status' => $d->status,
            'file_uploaded' => (bool) $d->has_file,
            'note' => PrivateText::clean($d->note),
            'added' => $this->time($d->created_at),
            'last_change' => $this->time($d->updated_at),
        ])->all(), 'open_the_documents_here' => $this->website('admin-panel/kyc-documents')];
    }

    // --- Marketers ---

    private function listMarketers(array $input): array
    {
        $query = $this->marketers();
        $approved = fn ($q) => $q->where(fn ($w) => $w->doesntHave('marketerProfile')
            ->orWhereHas('marketerProfile', fn ($p) => $p->where('application_status', MarketerProfile::STATUS_APPROVED)));
        match ($input['status'] ?? null) {
            'active' => $approved($query)->where('banned', 0),
            'inactive' => $approved($query)->where('banned', 1),
            'pending', 'rejected' => $query->whereHas('marketerProfile', fn ($p) => $p->where('application_status', $input['status'])),
            default => null,
        };
        if (isset($input['search'])) {
            $like = $this->like($input['search']);
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('business_name', 'like', $like));
        }
        $found = $query->latest('id')->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));
        $totals = app(MarketerCommissionService::class)->totals();
        $clients = $this->activeClients()->whereIn('marketer_user_id', $found->pluck('id'))->selectRaw('marketer_user_id, COUNT(*) as n')->groupBy('marketer_user_id')->pluck('n', 'marketer_user_id');

        return [
            'applications_waiting' => MarketerProfile::where('application_status', MarketerProfile::STATUS_PENDING)->count(),
            'admin_will_give_all_marketers' => round(array_sum(array_map(fn ($t) => $t['payable'] + $t['invoiced'], $totals)), 2),
        ] + $this->pageOf($found) + ['marketers' => $found->getCollection()->map(fn (User $u) => $this->marketerLine($u, $totals[$u->id] ?? null, (int) ($clients[$u->id] ?? 0)))->all()];
    }

    private function getMarketer(array $input): array|string
    {
        $user = $this->marketers()->find($input['marketer_id']);
        if (!$user) {
            return 'There is no such marketer. Use list_marketers to find them.';
        }
        $clients = $this->activeClients()->where('marketer_user_id', $user->id)->with('dropshipper:id,name')->latest('id')->get();
        $orders = Order::whereIn('marketer_client_id', $clients->pluck('id'))
            ->selectRaw('marketer_client_id, COUNT(*) as n, SUM(CASE WHEN status IN (6, 9, 10, 13) THEN 1 ELSE 0 END) as delivered')
            ->groupBy('marketer_client_id')->toBase()->get()->keyBy('marketer_client_id');
        $profile = $user->marketerProfile;

        return $this->marketerLine($user, app(MarketerCommissionService::class)->totals($user->id), $clients->count()) + [
            'profile' => $profile ? [
                'headline' => PrivateText::clean($profile->headline),
                'about' => PrivateText::clean($profile->bio),
                'skills' => $profile->skills,
                'niche' => $profile->niche,
                'campaign_type' => $profile->campaign_type,
                'ad_spend_usd' => $profile->ad_spend_usd,
                'campaigns_run' => $profile->campaigns_run,
                'rejection_reason' => PrivateText::clean($profile->rejection_reason),
            ] : null,
            'clients' => $clients->take(self::LIST_LIMIT)->map(fn (MarketerClient $c) => [
                'dropshipper_id' => $c->dropshipper_user_id,
                'name' => PrivateText::clean($c->dropshipper?->name),
                'since' => $this->time($c->accepted_at),
                'orders_with_this_marketer' => (int) ($orders[$c->id]->n ?? 0),
                'delivered' => (int) ($orders[$c->id]->delivered ?? 0),
            ])->values()->all(),
            'services' => MarketerService::where('user_id', $user->id)->latest('id')->get()->map(fn (MarketerService $s) => [
                'title' => PrivateText::clean($s->title), 'skill' => $s->skill, 'price_from' => $s->price_from, 'delivery_days' => $s->delivery_days, 'status' => $s->status,
            ])->all(),
            'sourcing_requests_by_status' => $this->countBy(PartnerProductRequirement::where('partner_id', $user->id), 'status'),
            'hires_by_status' => $this->countBy(FreelanceHire::where('freelancer_id', $user->id), 'status'),
        ] + $this->marketerSafety($user);
    }

    private function marketers()
    {
        return User::where('user_type', 'marketer')->select(['id', 'name', 'business_name', 'user_type', 'banned', 'marketer_commission_rate', 'created_at'])->with('marketerProfile');
    }

    private function activeClients()
    {
        return MarketerClient::whereNotNull('active_dropshipper_user_id')->whereNull('ended_at');
    }

    private function marketerLine(User $u, ?array $money, int $clients): array
    {
        return [
            'id' => $u->id,
            'name' => PrivateText::clean($u->name),
            'business' => PrivateText::clean($u->business_name),
            'application' => $u->marketerProfile?->application_status ?? 'approved',
            'active_account' => (int) $u->banned === 0,
            'level' => $u->marketerProfile?->level,
            'joined' => $this->time($u->created_at),
            'clients_now' => $clients,
            'commission_percent' => app(MarketerCommissionService::class)->rateFor($u),
            'orders_with_commission' => $money['commissioned_orders'] ?? 0,
            'commission_ever' => $money['earned_total'] ?? 0.0,
            'commission_paid' => $money['paid'] ?? 0.0,
            'admin_will_give' => round(($money['payable'] ?? 0) + ($money['invoiced'] ?? 0), 2),
        ];
    }

    // --- shared ---

    private function person(?User $u): ?array
    {
        return $u ? ['id' => $u->id, 'name' => PrivateText::clean($u->name), 'type' => $u->user_type] : null;
    }

    private function countBy($query, string $column): array
    {
        return $query->toBase()->selectRaw("{$column} as k, COUNT(*) as n")->groupBy($column)->orderByDesc('n')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all();
    }
}
