export interface SettingsValues {
    confirm_below: number;
    confirm_above: number;
    long_threshold: number;
    max_questions: number;
    expire_hours: number;
    morning_time: string;
    morning_enabled: boolean;
    morning_empty_message: boolean;
    catchup_window_hours: number;
    technician_names: string[];
}

export interface ConflictSetting {
    key: string;
    label: string;
    options: Record<string, string>;
    value: string;
    default: string;
}

export interface TelegramUserRow {
    telegram_id: number;
    chat_name: string | null;
    started_at: string | null;
    revoked_at: string | null;
    status: 'aktif' | 'dicabut';
}

export interface ExportRow {
    id: string;
    size: number;
    created_at: string;
}

export interface BusinessProfileData {
    name: string;
    address: string;
    phone: string | null;
    email: string | null;
    bank_account: string | null;
    default_payment_terms: string | null;
    default_warranty: string | null;
    default_notes: string | null;
    logo_url: string | null;
    stamp_url: string | null;
    signature_url: string | null;
}
