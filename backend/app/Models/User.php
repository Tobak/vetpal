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
        // What to call whoever is reading — the signed-in row's own, where
        // 'name' is as often the practice's as a person's. The dashboard's
        // greeting is what reads it; empty is the normal state.
        'nickname',
        'email',
        'locale',
        'password',
        // The practice's own letterhead, typed in its settings: what it is
        // called, where it is, how it is reached and its ΑΦΜ. What a printed
        // prescription has to carry (Reg. (EU) 2019/6 art. 105(5)(d)), and
        // nothing an account can see or pay with — so ordinary fields, unlike
        // plan and clinic_id. The route that writes them is the account
        // holder's alone (App\Http\Middleware\EnsureClinicOwner).
        'clinic_name',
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
            // How far this person has read the clinic's conversation [327]:
            // moved in the row itself (App\Repositories\ChatRepository), never
            // written from here and never mass assignable — it is what decides
            // which messages they are told about.
            'chat_seen_id' => 'integer',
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

    /**
     * **What the practice is called** [330] — its own name where it has given
     * one, and the name on the account where it has not.
     *
     * `name` is «your name or the clinic's» and was for years the only name
     * there was, so a practice typed its own into it: every account that
     * existed before `clinic_name` is one of those, which is why empty falls
     * back to it rather than to nothing. Ask it of the **clinic's** row
     * (`clinicRow()`), as the letterhead is asked.
     *
     * This is the clinic as it is **named to somebody**: in the rail, over the
     * conversation, on a printed sheet, in an owner's portal and in an
     * invitation. What names the *account* — the administration pages, the
     * account log, a support message — goes on being `name`, because that is
     * whose account it is.
     */
    public function clinicName(): string
    {
        $own = trim((string) $this->clinic_name);

        return $own !== '' ? $own : (string) $this->name;
    }

    /**
     * The same thing as SQL, for the reads that name a clinic without loading
     * it: the portal's practices, an owner's push, an invitation. On the alias
     * given, or the table's own columns.
     *
     * Every identifier in it is written here, which is what makes it safe to
     * hand to `selectRaw` (SKILLS §5).
     */
    public static function nameSql(?string $alias = null): string
    {
        $at = $alias === null ? '' : '`'.$alias.'`.';

        return "coalesce(nullif($at`clinic_name`, ''), $at`name`)";
    }

    /**
     * The practice's letterhead, as every sheet the app prints heads itself:
     * its name, where it is, how it is reached and its ΑΦΜ
     * (App\Services\ProfileService::updatePractice writes it).
     *
     * One copy for all of them — the prescription, the statements an owner
     * signs, an animal's history — because it is one letterhead: a second
     * array of the same five columns would be the thing that drifts. Ask it of
     * the **clinic's** row (`clinicRow()`), so a colleague invited into a
     * clinic prints the clinic's and not their own blank one.
     *
     * @return array<string, string|null>
     */
    public function letterhead(): array
    {
        return [
            // What the practice calls itself, falling back to the account's
            // name [330]: a sheet is headed by the clinic and not by whoever
            // of it printed the sheet.
            'name' => $this->clinicName(),
            'address' => $this->address,
            'town' => $this->town,
            'postal_code' => $this->postal_code,
            'phone' => $this->phone,
            'vat_number' => $this->vat_number,
            'email' => (string) $this->email,
        ];
    }

    /** @return BelongsTo<self, $this> */
    public function clinicOwner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'clinic_id');
    }
}
