<?php

namespace App\Services;

use App\Exceptions\RecordException;
use App\Models\User;
use App\Repositories\AccountRepository;

/**
 * The administrators' view of the accounts: each one's plan, whether it may
 * sign in, how big its clinic is. A deactivated account is signed out at
 * once and can't sign in again until it is activated.
 */
class AccountService
{
    public const PLANS = ['trial', 'basic', 'clinic', 'pro'];

    public function __construct(private AccountRepository $accounts) {}

    public function all(): array
    {
        return array_map(fn (object $a) => [
            'id' => (int) $a->id, 'name' => $a->name, 'email' => $a->email, 'plan' => $a->plan,
            'active' => (bool) $a->active, 'is_admin' => (bool) $a->is_admin, 'created_at' => $a->created_at,
            'owners' => (int) $a->owners, 'patients' => (int) $a->patients, 'appointments' => (int) $a->appointments,
            'storage_bytes' => (int) $a->storage_bytes, 'unread_messages' => (int) $a->unread_messages,
            'last_active' => $a->last_active ? date('Y-m-d H:i', (int) $a->last_active) : null,
        ], $this->accounts->all());
    }

    /** Change an account's plan and / or whether it may sign in; never one's own access. */
    public function update(User $admin, int $id, array $input): array
    {
        $user = $this->accounts->find($id) ?? throw RecordException::notFound();
        $values = [];
        if (array_key_exists('plan', $input)) {
            if (! in_array($input['plan'], self::PLANS, true)) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Plan')])]);
            }
            $values['plan'] = $input['plan'];
        }
        if (array_key_exists('active', $input)) {
            if (! is_bool($input['active'])) {
                throw new RecordException([__(':field: invalid value', ['field' => __('Active')])]);
            }
            if (! $input['active'] && $user->id === $admin->id) {
                throw new RecordException([__('You can\'t deactivate your own account.')]);
            }
            $values['active'] = $input['active'];
        }
        $this->accounts->update($user, $values);
        if (($values['active'] ?? true) === false) {
            $this->accounts->endSessions($user->id);
        }

        return collect($this->all())->firstWhere('id', $user->id);
    }
}
