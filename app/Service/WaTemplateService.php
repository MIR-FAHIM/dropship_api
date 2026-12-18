<?php

namespace App\Service;

use App\Models\EcommerceWebsiteLead;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadRole;
use App\Models\MarketerProfile;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessageTemplate;
use App\Models\WaTemplateSend;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fills WhatsApp templates with a person's details.
 *
 * Placeholders: {key}, or {key|fallback} where the fallback is used when the value is empty,
 * e.g. "আসসালামু আলাইকুম {name|ভাই}!". Unknown keys are left as they are so the admin sees them.
 *
 * Targets: lead, ecommerce_lead, user (dropshipper / supplier / marketer), wa_conversation, phone.
 */
class WaTemplateService
{
    public const SITE_LINK = 'https://resellerbrain.com';
    public const PANEL_LINK = 'https://resellerbrain.com/app';
    public const TAKE_CARE_LINK = 'https://resellerbrain.com/app/take-care';

    /** key => [Bangla label, example shown in the editor preview] */
    public const VARIABLES = [
        'name' => ['নাম', 'রাকিব'],
        'first_name' => ['নামের প্রথম অংশ', 'রাকিব'],
        'phone' => ['ফোন নম্বর', '01712345678'],
        'business_name' => ['ব্যবসার নাম', 'Rakib Fashion'],
        'role' => ['ধরন (ড্রপশিপার / সাপ্লায়ার ...)', 'ড্রপশিপার'],
        'user_id' => ['অ্যাকাউন্ট আইডি', '1024'],
        'lead_status' => ['লিড স্ট্যাটাস', 'যোগাযোগ হয়েছে'],
        'followup' => ['ফলো-আপ ট্যাগ', 'আগ্রহী'],
        'product' => ['আগ্রহের পণ্য (লিড ট্যাগ)', 'Smart Watch'],
        'page_link' => ['পেজ লিংক', 'https://facebook.com/rakibfashion'],
        'inactive_situation' => ['নিষ্ক্রিয় থাকার কারণ (বাক্য)', 'আপনি কিছুদিন আগে ResellerBrain-এ রেজিস্ট্রেশন করেছিলেন। তবে এরপর আর কোনো Activity করেননি।'],
        'ecom_lead_type' => ['ইকমার্স লিডের ধরন', 'প্যাকেজ দেখতে চান'],
        'ecom_question' => ['ইকমার্স লিডের প্রশ্ন', 'খরচ কত?'],
        'admin_name' => ['আপনার (অ্যাডমিনের) নাম', 'সাকিব'],
        'date' => ['আজকের তারিখ', '18/12/2026'],
        'site_link' => ['ওয়েবসাইট লিংক', self::SITE_LINK],
        'panel_link' => ['প্যানেল লিংক', self::PANEL_LINK],
        'take_care_link' => ['Take Care ফর্ম লিংক', self::TAKE_CARE_LINK],
    ];

    private const ROLE_LABELS = [
        'dropshipper' => 'ড্রপশিপার', 'reseller' => 'ড্রপশিপার', 'customer' => 'ড্রপশিপার',
        'seller' => 'ড্রপশিপার', 'supplier' => 'সাপ্লায়ার', 'vendor' => 'সাপ্লায়ার',
        'marketer' => 'মার্কেটার', 'admin' => 'অ্যাডমিন',
    ];

    private const LEAD_STATUS_LABELS = [
        'new' => 'নতুন', 'contacted' => 'যোগাযোগ হয়েছে', 'converted' => 'কনভার্টেড',
        'cancelled' => 'বাতিল', 'reactivated' => 'আবার সক্রিয়',
    ];

    private const FOLLOWUP_LABELS = [
        'phone_off' => 'ফোন বন্ধ', 'no_answer' => 'ফোন ধরেননি', 'call_later' => 'পরে কল',
        'messaged' => 'মেসেজ পাঠানো হয়েছে', 'interested' => 'আগ্রহী', 'not_interested' => 'আগ্রহী নন',
    ];

    private const ECOM_TYPE_LABELS = [
        EcommerceWebsiteLead::TYPE_INTERESTED_LATER => 'আগ্রহী — পরে কথা বলবেন',
        EcommerceWebsiteLead::TYPE_QUESTION => 'প্রশ্ন করেছেন',
        EcommerceWebsiteLead::TYPE_SHOW_PACKAGES => 'প্যাকেজ দেখতে চান',
    ];

    /** Example values, for the template editor preview. */
    public static function sampleValues(): array
    {
        return array_map(fn ($v) => $v[1], self::VARIABLES);
    }

    /**
     * The person behind a target: their values for the placeholders, phone and which audiences fit.
     *
     * @return array{values: array<string,string>, phone: ?string, name: ?string, audiences: array<int,string>}|null
     */
    public function context(string $type, ?int $id, ?User $admin, ?string $phone = null): ?array
    {
        $values = array_fill_keys(array_keys(self::VARIABLES), '');
        $audiences = [];
        $now = Carbon::now('Asia/Dhaka');

        $values['admin_name'] = (string) ($admin?->name ?? '');
        $values['date'] = $now->format('d/m/Y');
        $values['site_link'] = self::SITE_LINK;
        $values['panel_link'] = self::PANEL_LINK;
        $values['take_care_link'] = self::TAKE_CARE_LINK;

        $user = null;

        switch ($type) {
            case 'lead':
                $lead = Lead::with(['user', 'productTag'])->find($id);
                if (!$lead) {
                    return null;
                }
                $user = $lead->user;
                $values['name'] = (string) ($lead->name ?: $user?->name);
                $phone = $lead->phone_normalized ?: $lead->phone;
                $values['role'] = $this->roleLabel($lead->role);
                $values['lead_status'] = self::LEAD_STATUS_LABELS[$lead->status] ?? (string) $lead->status;
                $values['followup'] = self::FOLLOWUP_LABELS[$lead->followup_tag] ?? (string) $lead->followup_tag;
                $values['product'] = (string) ($lead->productTag?->name ?? '');
                $values['page_link'] = (string) ($lead->page_link ?? '');
                $values['inactive_situation'] = $lead->inactive_reason === 'went_quiet'
                    ? 'আপনি ResellerBrain-এ কাজ শুরু করেছিলেন, তবে কিছুদিন ধরে আর কোনো Activity নেই।'
                    : 'আপনি কিছুদিন আগে ResellerBrain-এ রেজিস্ট্রেশন করেছিলেন। তবে এরপর আর কোনো Activity করেননি।';
                $audiences = ['lead', (string) $lead->role];
                break;

            case 'ecommerce_lead':
                $ecom = EcommerceWebsiteLead::with('user')->find($id);
                if (!$ecom) {
                    return null;
                }
                $user = $ecom->user;
                $values['name'] = (string) ($user?->name ?? '');
                $phone = $user?->phone;
                $values['ecom_lead_type'] = self::ECOM_TYPE_LABELS[$ecom->lead_type] ?? (string) $ecom->lead_type;
                $values['ecom_question'] = (string) ($ecom->message ?? '');
                $audiences = ['ecommerce_lead', 'dropshipper'];
                break;

            case 'user':
                $user = User::find($id);
                if (!$user) {
                    return null;
                }
                $values['name'] = (string) $user->name;
                $phone = $user->phone;
                $audiences = [$this->audienceForUser($user)];
                break;

            case 'wa_conversation':
                $conv = WaConversation::with('user')->find($id);
                if (!$conv) {
                    return null;
                }
                $user = $conv->user;
                $values['name'] = (string) ($user?->name ?: $conv->profile_name);
                $phone = $conv->phone;
                $audiences = $user ? [$this->audienceForUser($user)] : [];
                break;

            case 'phone':
                break;

            default:
                return null;
        }

        if ($user) {
            $values['user_id'] = (string) $user->id;
            $values['business_name'] = (string) ($user->business_name
                ?: ($user->user_type === 'marketer' ? MarketerProfile::where('user_id', $user->id)->value('business_name') : '')
                ?: '');
            if ($values['role'] === '') {
                $values['role'] = $this->roleLabel($user->user_type);
            }
        }

        $values['phone'] = (string) ($phone ?? '');
        $values['name'] = trim(preg_replace('/\s+/u', ' ', $values['name']));
        $values['first_name'] = $values['name'] !== '' ? explode(' ', $values['name'])[0] : '';

        return [
            'values' => $values,
            'phone' => $phone ? (string) $phone : null,
            'name' => $values['name'] !== '' ? $values['name'] : null,
            'audiences' => array_values(array_unique(array_filter($audiences))),
        ];
    }

    /**
     * Replaces {key} / {key|fallback}. Returns the text and the keys that had no value (and no fallback).
     *
     * @return array{text: string, missing: array<int,string>}
     */
    public static function render(string $body, array $values): array
    {
        $missing = [];
        $text = preg_replace_callback('/\{([a-z_]+)(?:\|([^{}]*))?\}/u', function ($m) use ($values, &$missing) {
            $key = $m[1];
            if (!array_key_exists($key, self::VARIABLES)) {
                return $m[0]; // unknown: leave it so the admin notices
            }
            $value = trim((string) ($values[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
            if (isset($m[2])) {
                return $m[2];
            }
            $missing[] = $key;

            return '';
        }, $body);

        // Tidy spaces left by empty values ("হ্যালো  !" -> "হ্যালো!").
        $text = preg_replace('/[ \t]{2,}/u', ' ', $text);
        $text = preg_replace('/[ \t]+([!?.,।])/u', '$1', $text);

        return ['text' => trim($text), 'missing' => array_values(array_unique($missing))];
    }

    /** Placeholder keys used in a body that this system does not know. */
    public static function unknownKeys(string $body): array
    {
        preg_match_all('/\{([a-z_]+)(?:\|[^{}]*)?\}/u', $body, $m);

        return array_values(array_unique(array_diff($m[1], array_keys(self::VARIABLES))));
    }

    /** https://wa.me/8801XXXXXXXXX?text=... (null when there is no phone). */
    public static function waLink(?string $phone, ?string $text = null): ?string
    {
        $digits = Lead::normalizePhone($phone);
        if ($digits === '') {
            return null;
        }
        $intl = str_starts_with($digits, '880') ? $digits : (str_starts_with($digits, '0') ? '88' . $digits : $digits);

        return 'https://wa.me/' . $intl . ($text !== null && $text !== '' ? '?text=' . rawurlencode($text) : '');
    }

    /**
     * Records that an admin messaged someone, and updates the lead / ecommerce lead the same way
     * the WhatsApp button already does (contact logged, New becomes Contacted).
     */
    public function recordUse(array $data, ?User $admin): WaTemplateSend
    {
        return DB::transaction(function () use ($data, $admin) {
            $template = !empty($data['template_id']) ? WaMessageTemplate::find($data['template_id']) : null;

            $send = WaTemplateSend::create([
                'template_id' => $template?->id,
                'target_type' => $data['target_type'],
                'target_id' => $data['target_id'] ?? null,
                'phone' => isset($data['phone']) ? mb_substr((string) $data['phone'], 0, 32) : null,
                'channel' => $data['channel'] ?? 'wa_link',
                'body' => (string) ($data['body'] ?? ''),
                'sent_by' => $admin?->id,
                'created_at' => now(),
            ]);

            if ($template) {
                $template->increment('usage_count', 1, ['last_used_at' => now()]);
            }

            if ($data['target_type'] === 'lead' && !empty($data['target_id']) && ($send->channel !== 'copy')) {
                $this->logLeadContact((int) $data['target_id'], $admin, $template);
            }

            if ($data['target_type'] === 'ecommerce_lead' && !empty($data['target_id']) && ($send->channel !== 'copy')) {
                $ecom = EcommerceWebsiteLead::find($data['target_id']);
                if ($ecom && $ecom->status === EcommerceWebsiteLead::STATUS_NEW) {
                    $ecom->update([
                        'status' => EcommerceWebsiteLead::STATUS_CONTACTED,
                        'contacted_by' => $admin?->id,
                        'contacted_at' => now(),
                    ]);
                }
            }

            return $send;
        });
    }

    /** Same as POST /leads/{id}/contact (channel whatsapp), with the template name in the note. */
    private function logLeadContact(int $leadId, ?User $admin, ?WaMessageTemplate $template): void
    {
        $lead = Lead::find($leadId);
        if (!$lead) {
            return;
        }
        LeadActivity::create([
            'lead_id' => $lead->id,
            'admin_id' => $admin?->id,
            'type' => 'whatsapp',
            'note' => $template ? 'Template: ' . $template->name : null,
            'created_at' => now(),
        ]);
        $lead->last_contacted_at = now();
        if ($lead->status === 'new') {
            $lead->status = 'contacted';
            LeadActivity::create([
                'lead_id' => $lead->id,
                'admin_id' => $admin?->id,
                'type' => 'status_changed',
                'from_value' => 'new',
                'to_value' => 'contacted',
                'created_at' => now(),
            ]);
        }
        $lead->save();
    }

    private function roleLabel(?string $role): string
    {
        $role = strtolower((string) $role);
        if ($role === '') {
            return '';
        }

        return self::ROLE_LABELS[$role] ?? (string) (LeadRole::where('value', $role)->value('label') ?: $role);
    }

    private function audienceForUser(User $user): string
    {
        return match (strtolower((string) $user->user_type)) {
            'marketer' => 'marketer',
            'vendor', 'supplier' => 'supplier',
            default => 'dropshipper',
        };
    }
}
