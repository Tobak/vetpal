<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'locale',
        'password',
    ];

    /** As the database's defaults, so a new account (not yet read back) is already active, on Basic, not an administrator. */
    protected $attributes = [
        'plan' => 'basic',
        'active' => true,
        'is_admin' => false,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            // Set by administrators only (never mass assignable): App\Services\AccountService, vetpal:admin.
            'active' => 'boolean',
            'is_admin' => 'boolean',
            'storage_limit' => 'integer',
            'paid_blocks' => 'integer',
            // SMS to the owners: given and sent. Moved in the row itself
            // (App\Repositories\SmsRepository), never written from here.
            'sms_credits' => 'integer',
            'sms_used' => 'integer',
        ];
    }
}
