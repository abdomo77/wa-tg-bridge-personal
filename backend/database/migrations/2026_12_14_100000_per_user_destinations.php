<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Add Telegram account sessions and distinguish Slack and Telegram routes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('tg_user_id')->nullable()->unique();
            $table->string('username', 64)->nullable();
            $table->string('display_name', 128)->nullable();
            $table->text('session')->nullable(); // encrypted MTProto session: full access to the account
            $table->string('status', 20)->default('pending')->index(); // pending, active, revoked, error
            $table->string('last_error')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamps();
        });

        Schema::table('telegram_bots', function (Blueprint $table) {
            $table->string('platform', 20)->default('telegram')->after('user_id'); // telegram, slack
            $table->foreignId('telegram_account_id')->nullable()->after('platform')->constrained()->nullOnDelete();
        });

        Schema::table('bridge_connections', function (Blueprint $table) {
            $table->dropUnique(['live_telegram_id']);
        });
        Schema::table('bridge_connections', function (Blueprint $table) {
            $table->index('live_telegram_id');
            $table->string('live_route_key', 80)->nullable()->unique()->after('live_telegram_id');
        });

    }

    public function down(): void
    {
        Schema::table('bridge_connections', function (Blueprint $table) {
            $table->dropUnique(['live_route_key']);
            $table->dropColumn('live_route_key');
            $table->dropIndex(['live_telegram_id']);
        });
        Schema::table('bridge_connections', function (Blueprint $table) {
            $table->unique('live_telegram_id');
        });
        Schema::table('telegram_bots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('telegram_account_id');
            $table->dropColumn('platform');
        });
        Schema::dropIfExists('telegram_accounts');
    }
};
