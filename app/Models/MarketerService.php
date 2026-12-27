<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A service a partner (marketer) offers in the freelance marketplace. */
class MarketerService extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';

    /** Most services one partner can have. */
    public const MAX_PER_PARTNER = 10;

    protected $fillable = [
        'user_id', 'skill', 'title', 'short_description', 'description', 'cover_image', 'proof_image',
        'youtube_url', 'price_from', 'delivery_days', 'status',
        'images_status', 'images_reject_reason',
    ];

    protected $casts = [
        'price_from' => 'float',
        'delivery_days' => 'integer',
    ];

    protected $appends = ['youtube_id'];

    public function partner()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function hires()
    {
        return $this->hasMany(FreelanceHire::class, 'service_id');
    }

    public function getYoutubeIdAttribute(): ?string
    {
        return self::youtubeId($this->youtube_url);
    }

    /** Video id from a youtube.com/watch, youtu.be, /shorts/, /embed/ or /live/ link; null if not YouTube. */
    public static function youtubeId(?string $url): ?string
    {
        if (!$url) {
            return null;
        }
        $parts = parse_url(trim($url));
        $host = strtolower(preg_replace('/^(www\.|m\.)/', '', $parts['host'] ?? ''));
        $path = $parts['path'] ?? '';
        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', ltrim($path, '/'))[0] ?? null;
        } elseif (in_array($host, ['youtube.com', 'music.youtube.com'], true)) {
            if ($path === '/watch') {
                parse_str($parts['query'] ?? '', $q);
                $id = $q['v'] ?? null;
            } elseif (preg_match('#^/(shorts|embed|live)/([^/?]+)#', $path, $m)) {
                $id = $m[2];
            }
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }
}
