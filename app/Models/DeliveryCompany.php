<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliveryCompany extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_name',
        'balance',
        'support_number',
        'base_url',
        'contact_person_name',
        'email',
        'secondary_number',
        'is_active',
        'secret_key',
        'api_key',
        'client_context',
    ];

    /** Courier API keys: only the admin delivery-company endpoints show them (see KEYS). */
    public const KEYS = ['secret_key', 'api_key', 'client_context'];

    protected $hidden = self::KEYS;

    protected $casts = [
        'balance'   => 'decimal:2',
        'is_active' => 'boolean',
    ];
}
