import ConfirmDialog from '../ConfirmDialog';

interface OverpaymentDialogProps {
    open: boolean;
    message: string;
    processing?: boolean;
    onConfirm: () => void;
    onCancel: () => void;
}

export default function OverpaymentDialog({
    open,
    message,
    processing = false,
    onConfirm,
    onCancel,
}: OverpaymentDialogProps) {
    return (
        <ConfirmDialog
            open={open}
            title="Catat sebagai kelebihan bayar?"
            description={message}
            confirmLabel="Catat sebagai kelebihan bayar"
            cancelLabel="Batal"
            variant="primary"
            processing={processing}
            onConfirm={() => onConfirm()}
            onCancel={onCancel}
        >
            <p className="mt-3 text-sm text-text-muted">
                Seluruh nominal akan dicatat sebagai satu baris pembayaran bertanda kelebihan bayar. Kelebihannya
                tersimpan sebagai kredit klien pada invoice ini.
            </p>
        </ConfirmDialog>
    );
}
