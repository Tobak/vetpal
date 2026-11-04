<?php

namespace App\Models;

use Database\Factories\PortalUserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * An animal's owner, signed in to the portal (App\Services\PortalAuthService).
 *
 * Not a clinic and not in one: it has no clinic_id, no plan, no space and no
 * SMS, because none of those mean anything for a reader of somebody else's
 * records. What it can see is worked out from its address on every request
 * (App\Support\PortalOwner), so there is nothing on this row that decides it
 * — which is the point: a clinic changing the email changes what the portal
 * shows without anything here being put right.
 *
 * It is authenticated by the 'portal' guard, never by 'web'
 * (config/auth.php), and Sanctum is left looking at 'web' alone — so a portal
 * session reaches none of the clinic API and a clinic session none of the
 * portal's.
 */
class PortalUser extends Authenticatable
{
    /** @use HasFactory<PortalUserFactory> */
    use HasFactory;

    protected $table = 'portal_users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'password', 'locale', 'password_set_at'];

    /** @var list<string> */
    protected $hidden = ['password'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            // When the password was last set: a session older than this is turned
            // away (App\Http\Middleware\EnsurePortalSession), so changing or
            // resetting a password signs the other devices out.
            'password_set_at' => 'datetime',
        ];
    }
}
