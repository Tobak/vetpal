<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Somebody in the clinic did something that is not a record being saved or
 * deleted — told an owner, uploaded a file, answered a request, ran an
 * import — and it belongs in the activity log [342]
 * (App\Listeners\LogActivity, which also hears RecordSaved and RecordDeleted).
 *
 * An event and not a call on a service, so the services that raise it take
 * no new dependency and their unit tests stay as they are; the listener
 * writes nothing where nobody is signed in, which is also every unit test.
 *
 * `$action` is one of `App\Services\ActivityService::ACTIONS`. `$table` and
 * `$id` name the record it was about, where there is one; `$name` is what to
 * call it, and is worked out from the record when left null; `$detail` is the
 * little that is worth keeping beside it (a channel, a count, a file's title).
 */
class Acted
{
    use Dispatchable;

    public function __construct(
        public readonly string $action,
        public readonly ?string $table = null,
        public readonly ?string $id = null,
        public readonly ?string $name = null,
        public readonly ?string $detail = null,
    ) {}
}
