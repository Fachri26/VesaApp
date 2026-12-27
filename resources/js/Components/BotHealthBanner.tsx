import { Link } from '@inertiajs/react';

interface BotHealthBannerProps {
    warning: string | null;
}

export default function BotHealthBanner({ warning }: BotHealthBannerProps) {
    if (!warning) {
        return null;
    }

    return (
        <div
            role="alert"
            className="mb-4 flex flex-col gap-2 rounded-card border border-warning-fg/30 bg-warning-bg px-4 py-3 text-sm text-warning-fg sm:flex-row sm:items-center sm:justify-between"
        >
            <p>{warning}</p>
            <Link
                href="/pengaturan"
                className="shrink-0 font-semibold underline underline-offset-2"
            >
                Buka Pengaturan
            </Link>
        </div>
    );
}
