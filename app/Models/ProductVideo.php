<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One video of a product. See the create_product_videos_table migration for the columns.
 */
class ProductVideo extends Model
{
    use HasFactory;

    public const TYPE_LINK = 'link';
    public const TYPE_UPLOAD = 'upload';
    public const TYPES = [self::TYPE_LINK, self::TYPE_UPLOAD];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_HIDDEN = 'hidden';
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_HIDDEN];

    /** File extensions accepted for type = upload. */
    public const VIDEO_EXTENSIONS = ['mp4', 'webm', 'mov', 'm4v', 'ogg', 'ogv', 'mkv', '3gp'];

    protected $fillable = [
        'product_id',
        'type',
        'provider',
        'url',
        'upload_id',
        'thumbnail_upload_id',
        'attribute_value_id',
        'title',
        'duration_seconds',
        'sort_order',
        'is_primary',
        'status',
        'meta',
        'added_by',
    ];

    protected $casts = [
        'is_primary' => 'boolean',
        'sort_order' => 'integer',
        'duration_seconds' => 'integer',
        'meta' => 'array',
    ];

    protected $appends = ['video_url', 'thumbnail_url', 'embed_url'];

    /* ================= Relationships ================= */

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function upload()
    {
        return $this->belongsTo(Upload::class, 'upload_id');
    }

    public function thumbnail()
    {
        return $this->belongsTo(Upload::class, 'thumbnail_upload_id');
    }

    public function attributeValue()
    {
        return $this->belongsTo(AttributeValue::class, 'attribute_value_id');
    }

    /* ================= Scopes ================= */

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeOrdered($query)
    {
        return $query->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('id');
    }

    /* ================= Computed ================= */

    /** Playable / openable URL: the link itself, or the uploaded file's public URL. */
    public function getVideoUrlAttribute(): ?string
    {
        if ($this->type === self::TYPE_UPLOAD) {
            return $this->upload?->url;
        }

        return $this->url ?: null;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        if ($this->thumbnail) {
            return $this->thumbnail->url;
        }
        $id = $this->type === self::TYPE_LINK ? self::youtubeId((string) $this->url) : null;

        return $id ? "https://img.youtube.com/vi/{$id}/hqdefault.jpg" : null;
    }

    /** iframe-ready URL for providers that have one (YouTube, Vimeo, Facebook), else null. */
    public function getEmbedUrlAttribute(): ?string
    {
        if ($this->type !== self::TYPE_LINK || !$this->url) {
            return null;
        }
        $url = (string) $this->url;

        if ($id = self::youtubeId($url)) {
            return "https://www.youtube.com/embed/{$id}";
        }
        if (preg_match('~vimeo\.com/(?:video/)?(\d+)~i', $url, $m)) {
            return "https://player.vimeo.com/video/{$m[1]}";
        }
        if (self::detectProvider($url) === 'facebook') {
            return 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode($url) . '&show_text=false';
        }

        return null;
    }

    /* ================= Helpers ================= */

    public static function detectProvider(?string $url): string
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        $host = preg_replace('/^(www\.|m\.|web\.)/', '', $host);

        return match (true) {
            $host === '' => 'other',
            str_contains($host, 'youtube.com'), $host === 'youtu.be' => 'youtube',
            str_contains($host, 'facebook.com'), $host === 'fb.watch', $host === 'fb.com' => 'facebook',
            str_contains($host, 'tiktok.com') => 'tiktok',
            str_contains($host, 'instagram.com') => 'instagram',
            str_contains($host, 'vimeo.com') => 'vimeo',
            str_contains($host, 'drive.google.com') => 'drive',
            default => 'other',
        };
    }

    public static function youtubeId(string $url): ?string
    {
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})~i', $url, $m)) {
            return $m[1];
        }

        return null;
    }
}
