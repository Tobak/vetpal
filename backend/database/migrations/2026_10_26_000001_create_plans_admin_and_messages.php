<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Running VetPal as a service: each account's plan and whether it may sign
 * in, the administrators who manage them, and the messages people send —
 * from inside the app (suggestions, problems…) and from the public contact
 * form of the landing page. Nothing is emailed: messages are read in the
 * administration pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->enum('plan', ['basic', 'clinic', 'pro'])->default('basic')->after('locale');
            $t->boolean('active')->default(true)->after('plan');
            $t->boolean('is_admin')->default(false)->after('active');
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->enum('source', ['app', 'landing']);
            // From the app: the account that wrote it (kept even if the account goes, without the link).
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->enum('category', ['suggestion', 'problem', 'question', 'account', 'other'])->nullable();
            // From the landing page: who to answer.
            $t->string('name', 100)->nullable();
            $t->string('email', 255)->nullable();
            $t->string('phone', 30)->nullable();
            $t->text('message');
            // Context for an app message: the page, the browser, the app's version.
            $t->string('page', 255)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->string('app_version', 20)->nullable();
            $t->enum('status', ['unread', 'read', 'answered'])->default('unread');
            $t->text('reply')->nullable();
            $t->timestamp('replied_at')->nullable();
            $t->timestamps();
            $t->index(['source', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['plan', 'active', 'is_admin']);
        });
    }
};
