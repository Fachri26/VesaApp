import type { ReactNode } from 'react';

interface EmptyStateProps {
    title: string;
    description?: string;
    action?: ReactNode;
}

export default function EmptyState({ title, description, action }: EmptyStateProps) {
    return (
        <div className="flex flex-col items-center gap-2 rounded-card border border-dashed border-outline bg-surface px-6 py-10 text-center">
            <p className="text-section-title text-text">{title}</p>
            {description ? <p className="max-w-md text-sm text-text-muted">{description}</p> : null}
            {action ? <div className="mt-2">{action}</div> : null}
        </div>
    );
}
