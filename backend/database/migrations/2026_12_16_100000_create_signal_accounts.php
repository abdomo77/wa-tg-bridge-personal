<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Signal destination: the owner links their OWN Signal account as a linked device (QR scanned from the Signal
 * app) of the signal-cli daemon. The bridge writes to the destination (a number or username, e.g. an AI agent)
 * from it; replies come back over the daemon's event stream. Route space: "signal:{signal_account_id}".
 *
 * No secret is stored here: the account keys live in /state/signal (signal-cli, see runtime/start.sh).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signal_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('number', 32)->nullable();       // E.164 of the linked account (null for number-less accounts)
            $table->string('aci', 36)->nullable()->unique(); // Signal account identity (UUID): addresses it in signal-cli
            $table->string('device_link_uri', 512)->nullable(); // sgnl://linkdevice… while a QR link waits
            $table->timestamp('link_expires_at')->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending, active, expired, revoked, error
            $table->string('last_error')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamps();
        });

        Schema::table('telegram_bots', function (Blueprint $table) {
            $table->foreignId('signal_account_id')->nullable()->after('telegram_account_id')->constrained()->nullOnDelete();
            // ACI (UUID) of a Signal destination: where messages are sent, and the only sender read back.
            $table->string('signal_aci', 36)->nullable()->after('signal_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_bots', function (Blueprint $table) {
            $table->dropColumn('signal_aci');
            $table->dropConstrainedForeignId('signal_account_id');
        });
        Schema::dropIfExists('signal_accounts');
    }
};
