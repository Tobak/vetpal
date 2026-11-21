<?php

namespace App\Services;

use App\Repositories\AdminUserRepository;

/**
 * The administration's Users page: every login, one row each, with what
 * support needs to tell them apart and to open the app as one of them (the
 * opening itself is ImpersonationService's, which takes any login).
 */
class AdminUserService
{
    public function __construct(private AdminUserRepository $users) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function page(array $filters): array
    {
        $page = $this->users->page($filters);

        return [
            'data' => array_map(fn (object $u) => $this->row($u), $page['data']),
            'total' => $page['total'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(object $u): array
    {
        return [
            'id' => (int) $u->id,
            'name' => (string) $u->name,
            'email' => (string) $u->email,
            // What the login is to its clinic: the account holder, a colleague they invited, or one of us.
            'role' => $u->is_admin ? 'admin' : ($u->clinic_id === null ? 'holder' : 'colleague'),
            'clinic_id' => $u->clinic_id === null ? (int) $u->id : (int) $u->clinic_id,
            'clinic' => (string) $u->clinic,
            'active' => (bool) $u->active,
            'clinic_active' => (bool) $u->clinic_active,
            'created_at' => substr((string) $u->created_at, 0, 10),
            'last_active' => $u->last_active ? date('Y-m-d H:i', (int) $u->last_active) : null,
        ];
    }
}
