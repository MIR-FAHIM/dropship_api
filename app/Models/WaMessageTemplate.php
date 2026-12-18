<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A ready-made WhatsApp message with placeholders, e.g. "আসসালামু আলাইকুম {name|ভাই}!".
 * See App\Service\WaTemplateService for the placeholders and how they are filled.
 */
class WaMessageTemplate extends Model
{
    use SoftDeletes;

    /** Built-in audiences. Lead roles added in the Lead Manager may be used as well. */
    public const AUDIENCES = ['general', 'lead', 'ecommerce_lead', 'dropshipper', 'supplier', 'marketer', 'nursing'];
    public const LANGUAGES = ['bn', 'en'];

    protected $fillable = [
        'name', 'audience', 'language', 'body', 'is_active', 'sort_order',
        'usage_count', 'last_used_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'usage_count' => 'integer',
        'last_used_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sends()
    {
        return $this->hasMany(WaTemplateSend::class, 'template_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Templates for any of these audiences, plus the general ones. */
    public function scopeForAudiences(Builder $query, array $audiences): Builder
    {
        $audiences = array_values(array_unique(array_filter(array_merge(['general'], $audiences))));

        return $query->whereIn('audience', $audiences);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
