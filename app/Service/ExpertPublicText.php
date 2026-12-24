<?php

namespace App\Service;

use App\Models\User;

/**
 * Text an expert (partner) typed, made safe to show to dropshippers: links, emails, phone numbers, @handles,
 * page names and the expert's own personal and business name become "•••". Dropshippers hire through
 * ResellerBrain, so an expert's service must not tell them how to reach the expert directly.
 *
 * It can not see text inside a picture, and it can not know a name written in another script than the account's.
 */
class ExpertPublicText
{
    public const HIDDEN = '•••';

    private const DIGIT = '[\d০-৯]';

    /** Words that say what the person does, not who they are. Never hidden on their own. */
    private const COMMON_WORDS = [
        'ads', 'advertising', 'agency', 'bangladesh', 'best', 'brand', 'business', 'care', 'content', 'creative', 'design', 'designer',
        'dhaka', 'digital', 'dropship', 'editor', 'expert', 'facebook', 'freelancer', 'google', 'graphic', 'graphics', 'group', 'growth', 'house',
        'instagram', 'limited', 'manager', 'market', 'marketer', 'marketing', 'media', 'mohammad', 'mohammed', 'muhammad', 'online', 'page',
        'photo', 'point', 'product', 'reseller', 'resellerbrain', 'sales', 'service', 'services', 'shop', 'smart', 'social', 'solution',
        'solutions', 'store', 'studio', 'support', 'team', 'tech', 'technology', 'test', 'tiktok', 'user', 'video', 'website', 'world', 'writer',
        'youtube', 'zone',
    ];

    /** @var string[] regexes for the expert's own names, longest first */
    private array $names;

    public function __construct(?User $expert)
    {
        $this->names = $expert ? $this->namePatterns($expert) : [];
    }

    public function clean(?string $text): string
    {
        $text = mb_scrub(trim((string) $text));
        if ($text === '') {
            return '';
        }
        // Invisible characters used to break up a number or a link. (Bangla itself needs U+200C and U+200D.)
        $text = preg_replace('/[\x{200B}\x{2060}\x{FEFF}]/u', '', $text);

        // Emails, also "name (at) gmail dot com"
        $text = $this->hide('/[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+/u', $text);
        $text = $this->hide('/[\w.+\-]+\s*(?:@|\(at\)|\[at\]|\sat\s)\s*(?:gmail|yahoo|outlook|hotmail|icloud)\b(?:\s*(?:\.|\(dot\)|\[dot\]|\sdot\s)\s*com)?/iu', $text);

        // Links, and domains without http. Domain endings that are also English words count only in small letters ("ads.In 3 days").
        $text = $this->hide('~(?:https?://|www\.)\S+~iu', $text);
        $text = $this->hide('~(?<![\w.])(?:[a-z0-9\-]+\.)+(?:com|net|org|info|biz|bd|io|xyz|agency|ly|gg|ee)(?![a-z0-9])(?:/\S*)?~iu', $text);
        $text = $this->hide('~(?<![\w.])(?:[A-Za-z0-9\-]+\.)+(?:me|co|in|us|be|tv|pro|app|dev|shop|store|online|site|link|page|digital|studio|tech)(?![A-Za-z0-9])(?:/\S*)?~u', $text);
        $text = $this->hide('/[a-z0-9\-]+\s*(?:\(dot\)|\[dot\]|\sdot\s)\s*(?:com|net|org|info|bd)\b/iu', $text);
        $text = $this->hide('/(?<![\w@])@[A-Za-z0-9_.]{3,}/u', $text);

        // "Facebook page: Some Name", "পেজের নাম: ..." up to the end of that part of the line
        $label = '(?:(?:facebook|fb|insta(?:gram)?|youtube|tiktok)\s*(?:page|id|profile|channel|group|account)|page\s*name|telegram|skype'
            . '|ফেসবুক\s*(?:পেজ|পেইজ|আইডি|প্রোফাইল)|(?:পেজের|পেইজের|চ্যানেলের)\s*নাম|ইউটিউব\s*চ্যানেল|টেলিগ্রাম)';
        $text = preg_replace('/(' . $label . '\s*(?:name|link|নাম|লিংক)?\s*[:：=]\s*)[^\n,;|।]+/iu', '$1' . self::HIDDEN, $text);

        $text = $this->hidePhones($text);
        foreach ($this->names as $pattern) {
            $text = $this->hide($pattern, $text);
        }

        // One mark is enough for several hidden parts in a row
        return trim(preg_replace('/•••(?:[\s,\/|\-]*•••)+/u', self::HIDDEN, $text));
    }

    /** Is there anything left to read besides the hidden marks? */
    public function hasWords(string $cleaned): bool
    {
        return preg_match('/\p{L}{2,}/u', $cleaned) === 1;
    }

    private function hide(string $pattern, string $text): string
    {
        return preg_replace($pattern, self::HIDDEN, $text) ?? $text;
    }

    /** Phone numbers in English or Bangla digits, with spaces, dots or dashes. Prices and day counts stay. */
    private function hidePhones(string $text): string
    {
        $sep = '[\s\-–().\/_*\x{200C}\x{200D}]{0,3}';

        return preg_replace_callback('/\+?' . self::DIGIT . '(?:' . $sep . self::DIGIT . '){8,}/u', function ($m) {
            $digits = preg_replace('/\D/', '', strtr($m[0], array_combine(
                ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range('0', '9'))));
            $isPhone = str_starts_with($m[0], '+')
                || preg_match('/(?:88)?01[3-9]\d{8}/', $digits)
                || preg_match('/' . self::DIGIT . '{10,}/u', $m[0]);

            return $isPhone ? self::HIDDEN : $m[0];
        }, $text) ?? $text;
    }

    /** The expert's business name, personal name and page name, as regexes. */
    private function namePatterns(User $expert): array
    {
        $phrases = [];
        foreach ([$expert->business_name, $expert->name] as $full) {
            $words = $this->words($full);
            // All common words ("Digital Marketing Agency") says nothing about who it is.
            if (!array_filter($words, fn ($w) => !$this->isCommon($w))) {
                continue;
            }
            $phrases[] = $words;
            while ($words && $this->isCommon(end($words))) {
                array_pop($words);
            }
            if (count($words) > 1) {
                $phrases[] = $words;
            }
        }
        // Each part of the personal name, and a one-word business name ("Shihab", "Chrip")
        $business = $this->words($expert->business_name);
        $singles = array_merge($this->words($expert->name), count($business) === 1 ? $business : [],
            $this->linkNames($expert->marketerProfile?->facebook_page), $this->linkNames($expert->marketerProfile?->portfolio_url));
        foreach ($singles as $word) {
            $phrases[] = [$word];
        }

        $patterns = [];
        foreach ($phrases as $words) {
            $joined = implode('', $words);
            if (mb_strlen($joined) < 4 || (count($words) === 1 && $this->isCommon($joined))) {
                continue;
            }
            // "Tech Maximize", "TechMaximize", "tech-maximize". A Bangla name may carry an ending (রহিমের).
            $body = implode('[\s\-_.]*', array_map(fn ($w) => preg_quote($w, '/'), $words));
            $patterns[$joined] = preg_match('/^[\x00-\x7F]+$/', $joined)
                ? '/(?<![A-Za-z0-9])' . $body . '(?![A-Za-z0-9])/iu'
                : '/(?<![\p{L}\p{M}])' . $body . '/iu';
        }
        uksort($patterns, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        return array_values($patterns);
    }

    /** facebook.com/techmaximize → techmaximize; techmaximize.com → techmaximize */
    private function linkNames(?string $url): array
    {
        $url = trim((string) $url);
        if ($url === '') {
            return [];
        }
        $parts = parse_url(preg_match('~^https?://~i', $url) ? $url : "https://{$url}") ?: [];
        $host = preg_replace('/^(?:www|m|web)\./', '', strtolower($parts['host'] ?? ''));
        if (preg_match('/(?:^|\.)(?:facebook|fb|instagram|behance|dribbble|linkedin|youtube|tiktok|github)\.(?:com|net)$/', $host)) {
            $segments = array_values(array_filter(explode('/', $parts['path'] ?? '')));
            $name = ltrim((string) end($segments), '@');
        } elseif (preg_match('/(?:^|\.)(?:google|notion|canva|dropbox|wixsite|blogspot|linktr)\./', $host)) {
            return [];
        } else {
            $name = explode('.', $host)[0];
        }

        return preg_match('/^(?=.*[a-z])[a-z0-9._\-]{5,}$/i', $name) && !in_array(strtolower($name), ['profile.php', 'pages', 'people', 'groups', 'share'], true)
            ? [$name] : [];
    }

    private function words(?string $text): array
    {
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function isCommon(string $word): bool
    {
        return in_array(mb_strtolower($word), self::COMMON_WORDS, true);
    }
}
