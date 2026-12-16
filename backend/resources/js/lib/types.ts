export interface User {
    id: number; name: string; email: string; locale: 'en' | 'ar';
    store_message_content: boolean; retention_days: number;
    notification_preferences: { email_on_failure: boolean; email_on_disconnect: boolean };
    transfer_consent_at: string | null; created_at: string;
}
export type Platform = 'telegram' | 'slack' | 'signal';
export interface SignalAccount {
    status: 'pending' | 'active' | 'expired' | 'revoked' | 'error'; number?: string | null; last_error?: string | null;
    linked_at?: string | null; link_uri?: string | null; link_expires_at?: string | null;
}
export interface TelegramAccount {
    status: 'none' | 'pending' | 'active' | 'revoked' | 'error'; username?: string | null; display_name?: string | null;
    last_error?: string | null; step?: 'qr' | 'code_sent' | 'password_needed' | 'open' | 'logged_out' | 'service_down' | 'disabled' | null;
    qr_url?: string | null; password_hint?: string | null; via_app?: boolean | null;
}
export interface Bot {
    id: number; platform: Platform; username: string; telegram_id: number | null; status: 'pending' | 'verified' | 'failed' | 'revoked';
    verification_method: string | null; verified_at: string | null; challenge_expires_at: string | null;
    health_status: 'unknown' | 'healthy' | 'degraded' | 'down'; last_seen_at: string | null;
    test_started_at: string | null; test_passed_at: string | null; last_error: string | null;
}
export interface BridgeState {
    step: 'whatsapp' | 'telegram' | 'activate' | 'done';
    business_number: string; click_to_chat: string | null; bridge_bot_username: string | null;
    slack_account: { member?: string; workspace?: string; manual?: boolean; client_session?: boolean } | null;
    slack_webhook: string;
    destinations: Platform[]; telegram_mode: 'bot' | 'account'; quick_bots: Partial<Record<Platform, string[]>>;
    telegram_account: Omit<TelegramAccount, 'step' | 'qr_url' | 'password_hint' | 'via_app'> | null;
    signal_account: SignalAccount | null;
    whatsapp: { id: number; phone: string; verified: boolean; verified_at: string | null; code_expires_at: string | null; window_open: boolean } | null;
    bots: Bot[];
    connection: { id: number; status: 'active' | 'paused'; version: number; activated_at: string; bot: Bot } | null;
    consent: boolean;
}
export interface MessageEvent {
    id: number; correlation_id: string; direction: 'wa_to_tg' | 'tg_to_wa'; type: string;
    status: 'queued' | 'held' | 'sent' | 'delivered' | 'read' | 'failed' | 'dropped';
    error_code: string | null; error_message: string | null; attempts: number; duration_ms: number | null;
    is_test: boolean; retry_available: boolean; content: Record<string, unknown> | null;
    received_at: string | null; sent_at: string | null; delivered_at: string | null; read_at: string | null; created_at: string;
    delivery_attempts?: { attempt: number; provider: string; outcome: string; http_status: number | null; error: string | null; duration_ms: number; created_at: string }[];
}
export interface Paginated<T> { data: T[]; meta?: { current_page: number; last_page: number; total: number }; current_page?: number; last_page?: number; total?: number }
export interface DailyPoint { date: string; inbound: number; outbound: number; failed?: number }
