<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'subtitle',
        'created_by',
        'send_to',
        'is_seen',
        'type',
        'is_active',
        'image',
        'module',
        'link', // page inside the panel that opens on a click
        'audience', // admin | user (see the add_audience_to_notifications migration)
    ];

    protected $casts = [
        'is_seen' => 'boolean',
        'is_active' => 'boolean',
    ];
}
