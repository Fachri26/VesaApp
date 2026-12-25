interface EntryCodeProps {
    code: string;
    className?: string;
}

export default function EntryCode({ code, className = '' }: EntryCodeProps) {
    return (
        <span className={`font-mono text-xs text-text-muted ${className}`} data-entry-code={code}>
            {code}
        </span>
    );
}
