<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // remember_token is kept: Auth::login($user, remember: true) requires it
            // even though shadow users have no password-based login.
            $table->dropColumn(['email_verified_at', 'password']);

            $table->unsignedBigInteger('parent_user_id')->unique()->after('id');
            $table->text('sso_access_token')->nullable()->after('email');
            $table->timestamp('token_expires_at')->nullable()->after('sso_access_token');
            $table->json('global_roles')->nullable()->after('token_expires_at');
            $table->string('subscription_tier')->nullable()->after('global_roles');
            $table->timestamp('last_synced_at')->nullable()->after('subscription_tier');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'parent_user_id',
                'sso_access_token',
                'token_expires_at',
                'global_roles',
                'subscription_tier',
                'last_synced_at',
            ]);

            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
        });
    }
};
