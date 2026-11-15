<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        // The practice's own letterhead, typed in its settings: where it is,
        // how it is reached and its ΑΦΜ. What a printed prescription has to
        // carry (Reg. (EU) 2019/6 art. 105(5)(d)), and nothing an account can
        // see or pay with — so ordinary fields, unlike plan and clinic_id.
        'address',
        'town',
        'postal_code',
        'phone',
        'vat_number',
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
            // When the subscription ends, if the clinic has cancelled it
            // (App\Services\SubscriptionService): a moment, read and never applied.
            'ends_at' => 'datetime',
        ];
    }

    /**
     * The clinic whose records this user works in: their own, or the one that
     * invited them. This is the id App\Http\Middleware\UseTenant hands to
     * App\Support\Tenant, so it decides what every query in the app can see.
     */
    public function clinicId(): int
    {
        return $this->clinic_id === null ? (int) $this->id : (int) $this->clinic_id;
    }

    /** Whether this user is the clinic, rather than someone invited into one. */
    public function isOwner(): bool
    {
        return $this->clinic_id === null;
    }

    /**
     * The row the clinic's own things live on — its plan, the space it is
     * allowed and charged for, its SMS, whether it may sign in at all. None
     * of those mean anything on a sub-user's row, so everything that reads
     * them asks for this one instead of the signed-in user.
     *
     * An owner is their own clinic and costs no query; only a sub-user pays
     * one, and Eloquent remembers it for the rest of the request.
     */
    public function clinicRow(): self
    {
        return $this->clinic_id === null ? $this : ($this->clinicOwner ?? $this);
    }

    /** @return BelongsTo<self, $this> */
    public function clinicOwner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'clinic_id');
    }
}
