import { useState } from 'react';
import { router } from '@inertiajs/react';
import Button from '../Button';
import ConfirmDialog from '../ConfirmDialog';
import { formatJamWib, formatTanggalTabel } from '../../lib/format';
import type { PortalTokenSummary } from './types';

interface LinkManagerProps {
    subjectType: 'unit' | 'schedule';
    subjectId: number;
    tokens: PortalTokenSummary[];
    available?: boolean;
    onToast?: (message: string) => void;
}

interface IssuedResponse {
    url?: unknown;
}

function csrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

async function requestJson(url: string, method: 'POST' | 'DELETE', body?: Record<string, unknown>): Promise<IssuedResponse> {
    const response = await fetch(url, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    let payload: unknown = null;

    try {
        payload = await response.json();
    } catch {
        payload = null;
    }

    if (!response.ok) {
        const message =
            payload !== null && typeof payload === 'object' && 'message' in payload
                ? String((payload as { message?: unknown }).message ?? '')
                : '';

        throw new Error(message || 'Permintaan tautan gagal diproses.');
    }

    return (payload ?? {}) as IssuedResponse;
}

export default function LinkManager({
    subjectType,
    subjectId,
    tokens,
    available = true,
    onToast,
}: LinkManagerProps) {
    const [expiresInDays, setExpiresInDays] = useState('30');
    const [processing, setProcessing] = useState(false);
    const [revokingId, setRevokingId] = useState<number | null>(null);
    const [issuedUrl, setIssuedUrl] = useState<string | null>(null);
    const [confirmRevoke, setConfirmRevoke] = useState<PortalTokenSummary | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    const title = subjectType === 'unit' ? 'Tautan status klien' : 'Tautan jadwal klien';
    const inputLabel = title;
    const description =
        subjectType === 'unit'
            ? 'Bagikan tautan ini agar klien melihat tahap dan catatan yang tampil ke klien.'
            : 'Bagikan tautan ini agar klien melihat jadwal dan dokumennya.';
    const endpoint =
        subjectType === 'unit' ? `/unit/${subjectId}/tautan` : `/jadwal/${subjectId}/tautan`;

    const reloadTokens = () => {
        router.reload({ preserveState: true, preserveScroll: true });
    };

    const issue = async () => {
        setProcessing(true);
        setError(null);
        setCopied(false);

        try {
            const payload = await requestJson(endpoint, 'POST', {
                expires_in_days: Number(expiresInDays),
            });

            if (typeof payload.url !== 'string' || payload.url === '') {
                throw new Error('Tautan baru tidak dapat dibuat.');
            }

            setIssuedUrl(payload.url);
            onToast?.('Tautan baru dibuat. Salin sekarang karena tautan hanya ditampilkan sekali.');
            reloadTokens();
        } catch (exception) {
            setError(exception instanceof Error ? exception.message : 'Gagal membuat tautan.');
        } finally {
            setProcessing(false);
        }
    };

    const copy = async () => {
        if (issuedUrl === null) {
            return;
        }

        try {
            if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(issuedUrl);
            } else {
                throw new Error('Browser tidak mendukung salin otomatis.');
            }

            setCopied(true);
            setError(null);
            onToast?.('Tautan disalin.');
        } catch {
            setCopied(false);
            setError('Browser tidak mendukung salin otomatis. Salin tautan secara manual.');
        }
    };

    const revoke = async () => {
        if (confirmRevoke === null) {
            return;
        }

        const id = confirmRevoke.id;
        setRevokingId(id);
        setError(null);

        try {
            await requestJson(`/tautan-portal/${id}`, 'DELETE');
            setConfirmRevoke(null);
            onToast?.('Tautan berhasil dicabut.');
            reloadTokens();
        } catch (exception) {
            setError(exception instanceof Error ? exception.message : 'Gagal mencabut tautan.');
        } finally {
            setRevokingId(null);
        }
    };

    if (!available) {
        return (
            <section className="rounded-card border border-outline bg-surface p-5">
                <h2 className="text-section-title text-text">{title}</h2>
                <p className="mt-1 text-sm text-text-muted">{description}</p>
                <input
                    type="text"
                    readOnly
                    disabled
                    value=""
                    data-available={false}
                    placeholder="Belum tersedia"
                    aria-label={inputLabel}
                    className="mt-3 min-h-[44px] w-full rounded-control border border-outline-input bg-surface-muted px-3 text-sm text-text-muted disabled:cursor-not-allowed"
                />
            </section>
        );
    }

    return (
        <section className="rounded-card border border-outline bg-surface p-5">
            <h2 className="text-section-title text-text">{title}</h2>
            <p className="mt-1 text-sm text-text-muted">{description}</p>

            <div className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                <label className="flex min-w-0 flex-1 flex-col gap-1 text-sm text-text">
                    <span className="text-xs font-medium text-text-muted">Masa berlaku</span>
                    <select
                        value={expiresInDays}
                        onChange={(event) => setExpiresInDays(event.target.value)}
                        disabled={processing}
                        aria-label="Masa berlaku tautan"
                        className="min-h-[44px] rounded-control border border-outline-input bg-surface px-3 text-sm text-text"
                    >
                        <option value="7">7 hari</option>
                        <option value="30">30 hari</option>
                        <option value="90">90 hari</option>
                        <option value="365">1 tahun</option>
                    </select>
                </label>
                <Button onClick={issue} loading={processing} disabled={processing}>
                    Buat tautan baru
                </Button>
            </div>

            {issuedUrl !== null ? (
                <div className="mt-4 flex flex-col gap-2">
                    <div className="flex items-center gap-2">
                        <input
                            type="text"
                            readOnly
                            value={issuedUrl}
                            aria-label={inputLabel}
                            onFocus={(event) => event.currentTarget.select()}
                            className="min-h-[44px] min-w-0 flex-1 rounded-control border border-outline-input bg-surface-muted px-3 text-sm text-text"
                        />
                        <Button variant="secondary" onClick={copy}>
                            Salin
                        </Button>
                    </div>
                    {copied ? (
                        <p role="status" className="text-xs text-success-fg">
                            Tautan disalin.
                        </p>
                    ) : null}
                    <p className="text-xs text-text-muted">
                        Tautan asli hanya ditampilkan sekali. Simpan atau bagikan sekarang.
                    </p>
                </div>
            ) : null}

            {error ? (
                <p role="alert" className="mt-3 rounded-card border border-danger-fg/30 bg-danger-bg px-3 py-2 text-sm text-danger-fg">
                    {error}
                </p>
            ) : null}

            <div className="mt-5 border-t border-outline pt-4">
                <h3 className="text-label font-semibold text-text">Tautan aktif</h3>
                {tokens.length === 0 ? (
                    <p className="mt-2 text-sm text-text-muted">Belum ada tautan aktif.</p>
                ) : (
                    <ul className="mt-3 flex flex-col gap-3">
                        {tokens.map((token) => (
                            <li
                                key={token.id}
                                className="flex flex-col gap-2 border-b border-outline pb-3 last:border-b-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 text-xs text-text-muted">
                                    <p className="text-sm text-text">
                                        Dibuat {formatTanggalTabel(token.created_at)} - {formatJamWib(token.created_at)}
                                    </p>
                                    <p className="mt-0.5">
                                        Kedaluwarsa {formatTanggalTabel(token.expires_at)} - {formatJamWib(token.expires_at)}
                                    </p>
                                    <p className="mt-0.5">
                                        Terakhir diakses:{' '}
                                        {token.last_accessed_at
                                            ? `${formatTanggalTabel(token.last_accessed_at)} - ${formatJamWib(token.last_accessed_at)}`
                                            : 'belum pernah'}
                                    </p>
                                </div>
                                <Button
                                    variant="danger"
                                    onClick={() => setConfirmRevoke(token)}
                                    disabled={revokingId !== null}
                                    className="shrink-0"
                                >
                                    Cabut tautan
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            <ConfirmDialog
                open={confirmRevoke !== null}
                title="Cabut tautan ini?"
                description="Tautan yang dicabut tidak dapat dibuka lagi. Data unit, jadwal, dan dokumen tetap tersimpan."
                confirmLabel="Cabut tautan"
                variant="danger"
                processing={revokingId !== null}
                onConfirm={revoke}
                onCancel={() => setConfirmRevoke(null)}
            />
        </section>
    );
}
