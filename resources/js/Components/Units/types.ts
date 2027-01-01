export interface UnitNoteChannelOption {
    value: string;
    label: string;
}

export interface UnitStatusLogRow {
    id: number;
    status: string;
    status_label: string;
    approved_amount: number | null;
    channel: string | null;
    actor: string;
    created_at: string | null;
}
