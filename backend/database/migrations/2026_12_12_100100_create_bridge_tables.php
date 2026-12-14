<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('phone_e164', 20)->unique();     // "+12025550123"
            $table->string('wa_id', 20)->nullable()->unique(); // verified sender id from Meta webhooks
            $table->string('verification_code_hash')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedTinyInteger('verification_attempts')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable(); // customer-service window anchor
            $table->timestamps();
            $table->index('user_id');
        });

        Schema::create('telegram_bots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('username', 64)->index();
            $table->unsignedBigInteger('telegram_id')->nullable(); // immutable Telegram bot id
            $table->string('status', 20)->default('pending')->index(); // pending, verified, failed, revoked
            $table->string('challenge_hash')->nullable();
            $table->timestamp('challenge_sent_at')->nullable();
            $table->timestamp('challenge_expires_at')->nullable();
            $table->string('verification_method', 20)->nullable(); // challenge, token
            $table->timestamp('verified_at')->nullable();
            $table->string('health_status', 20)->default('unknown'); // unknown, healthy, degraded, down
            $table->timestamp('last_health_check_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('test_started_at')->nullable();
            $table->timestamp('test_passed_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->index(['telegram_id', 'status']);
        });

        Schema::create('bridge_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_identity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('telegram_bot_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending')->index(); // pending, active, paused, disconnected
            $table->unsignedInteger('version')->default(1);
            // Set to the immutable Telegram bot id while status in (active, paused); NULL otherwise.
            // Unique => at most one live connection per destination bot (portable "partial unique").
            $table->unsignedBigInteger('live_telegram_id')->nullable()->unique();
            // Same trick: one live connection per WhatsApp identity.
            $table->unsignedBigInteger('live_whatsapp_identity_id')->nullable()->unique();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bridge_connection_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('connection_version');
            $table->unsignedInteger('replies_since_inbound')->default(0);
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_outbound_at')->nullable();
            $table->timestamps();
            $table->unique(['bridge_connection_id', 'connection_version']);
        });

        Schema::create('message_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('correlation_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bridge_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('connection_version')->nullable();
            $table->string('direction', 10); // wa_to_tg, tg_to_wa
            $table->string('type', 20);      // text, image, video, voice, audio, document, sticker, location, unsupported
            $table->string('status', 20)->default('queued'); // queued, held, sent, delivered, read, failed, dropped
            $table->string('source_message_id', 128)->nullable();
            $table->string('provider_message_id', 128)->nullable();
            $table->text('content')->nullable(); // encrypted; only when user opted in
            $table->string('error_code', 64)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('is_test')->default(false);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'status']);
            $table->index('provider_message_id');
            $table->index(['conversation_id', 'status']);
        });

        Schema::create('message_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_event_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('connection_version');
            $table->string('wa_message_id', 128);
            $table->unsignedBigInteger('tg_message_id');
            $table->unsignedBigInteger('tg_chat_id');
            $table->timestamps();
            $table->index(['conversation_id', 'wa_message_id']);
            $table->index(['conversation_id', 'tg_message_id']);
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->string('external_id', 191);
            $table->string('kind', 30);
            $table->string('status', 20)->default('received'); // received, processed, ignored, failed
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'external_id']);
            $table->index('created_at');
        });

        Schema::create('media_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_event_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('original_name')->nullable();
            $table->string('disk', 30);
            $table->string('path')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_event_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('attempt');
            $table->string('provider', 20);
            $table->string('outcome', 20); // success, retry, failed
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('period', 7); // YYYY-MM
            $table->unsignedInteger('inbound_count')->default(0);  // wa -> tg
            $table->unsignedInteger('outbound_count')->default(0); // tg -> wa
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedBigInteger('latency_ms_total')->default(0);
            $table->unsignedInteger('latency_samples')->default(0);
            $table->unsignedBigInteger('provider_cost_micros')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'date']);
            $table->index(['user_id', 'period']);
            $table->index('date');
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100)->index();
            $table->string('target_type', 100)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'system_settings', 'usage_records', 'delivery_attempts', 'media_attachments',
            'webhook_events', 'message_mappings', 'message_events', 'conversations', 'bridge_connections',
            'telegram_bots', 'whatsapp_identities'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
