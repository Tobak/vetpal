<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The log an administrator reads for one account: every change of its plan, of
 * the space it is charged for and of the room it is allowed — who made the
 * change, and what the account came to a month afterwards.
 *
 * Written by App\Services\AccountService (an administrator's change) and
 * App\Services\ProfileService (a clinic taking space on itself). Rows are
 * never changed or removed: they are what happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Who made it: the account itself, or an administrator. Kept by id and by
            // the name they had, so the log still reads once an account is gone.
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('by_name', 100);
            $table->string('kind', 16);                  // plan | space | allowance
            // How it read before and after: a plan's code, blocks charged for, or GB
            // allowed (null: whatever the plan comes with).
            $table->string('from', 60)->nullable();
            $table->string('to', 60)->nullable();
            $table->unsignedInteger('monthly_rate_eur'); // the rate the change left behind
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_events');
    }
};
