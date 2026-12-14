<?php

namespace App\Bridge\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Ownership proof: the dashboard shows a short-lived code; the user sends "VERIFY <code>" from their
 * WhatsApp account to the platform number. Meta's signed webhook then tells us the real sender id (wa_id).
 */
class PhoneVerification
{
    public const PATTERN = '/^\s*VERIFY\s+([A-Z0-9]{6})\s*$/i';

    /** @return array{identity: WhatsappIdentity, code: string} */
    public function start(User $user, string $phoneE164): array
    {
        $phone = '+'.preg_replace('/\D/', '', $phoneE164);

        return DB::transaction(function () use ($user, $phone) {
            $existing = WhatsappIdentity::query()->where('phone_e164', $phone)->lockForUpdate()->first();
            if ($existing && $existing->user_id !== $user->id) {
                if ($existing->verified_at) {
                    throw ValidationException::withMessages(['phone' => __('bridge.phone_taken')]);
                }
                $existing->delete(); // abandoned, unverified claim by another account
                $existing = null;
            }
            $code = Codes::generate(6);
            $identity = $existing ?? new WhatsappIdentity(['user_id' => $user->id, 'phone_e164' => $phone]);
            $identity->fill([
                'verification_code_hash' => Codes::hash($code),
                'code_expires_at' => now()->addMinutes(config('bridge.routing.verification_code_ttl_minutes')),
                'verification_attempts' => 0,
            ]);
            if (! $identity->verified_at) {
                $identity->wa_id = null;
            }
            $identity->save();
            AuditLog::record('whatsapp.verification_started', $user, $identity);

            return ['identity' => $identity, 'code' => $code];
        });
    }

    /**
     * Called from the inbound WhatsApp router for senders that are not verified yet.
     * Returns the verified identity, or null when the text is not a valid code.
     */
    public function attempt(string $waId, string $text): ?WhatsappIdentity
    {
        if (! preg_match(self::PATTERN, $text, $m)) {
            return null;
        }
        $limiterKey = 'wa-verify:'.$waId;
        if (RateLimiter::tooManyAttempts($limiterKey, config('bridge.routing.max_verification_attempts'))) {
            return null;
        }
        RateLimiter::hit($limiterKey, 3600);

        return DB::transaction(function () use ($m, $waId) {
            $identity = WhatsappIdentity::query()
                ->where('verification_code_hash', Codes::hash($m[1]))
                ->where('code_expires_at', '>', now())
                ->lockForUpdate()->first();
            if (! $identity) {
                return null;
            }
            // Another account already verified this WhatsApp sender.
            if (WhatsappIdentity::query()->where('wa_id', $waId)->where('id', '!=', $identity->id)->whereNotNull('verified_at')->exists()) {
                return null;
            }
            WhatsappIdentity::query()->where('wa_id', $waId)->where('id', '!=', $identity->id)->update(['wa_id' => null]);

            // The verified identity is the actual sender reported by Meta (it can differ in format from what the user typed).
            $phone = '+'.$waId;
            if ($phone !== $identity->phone_e164 && WhatsappIdentity::query()->where('phone_e164', $phone)->where('id', '!=', $identity->id)->exists()) {
                return null;
            }
            $identity->forceFill([
                'wa_id' => $waId,
                'phone_e164' => $phone,
                'verified_at' => now(),
                'verification_code_hash' => null,
                'code_expires_at' => null,
                'last_inbound_at' => now(),
            ])->save();
            AuditLog::record('whatsapp.verified', null, $identity, [], $identity->user_id);

            return $identity;
        });
    }
}
