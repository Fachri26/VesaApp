import type { KeyboardEvent, ReactNode } from 'react';

export interface TableColumn<T> {
    key: string;
    header: string;
    align?: 'left' | 'right';
    money?: boolean;
    render?: (row: T) => ReactNode;
}

interface TableProps<T> {
    columns: TableColumn<T>[];
    rows: T[];
    rowKey: (row: T) => string | number;
    onRowClick?: (row: T) => void;
    empty?: ReactNode;
    caption?: string;
}

function cellValue<T>(column: TableColumn<T>, row: T): ReactNode {
    if (column.render) {
        return column.render(row);
    }

    const value = (row as Record<string, unknown>)[column.key];

    return value === null || value === undefined || value === '' ? '-' : String(value);
}

export default function Table<T>({ columns, rows, rowKey, onRowClick, empty, caption }: TableProps<T>) {
    if (rows.length === 0) {
        return <div className="rounded-card border border-outline bg-surface p-6">{empty ?? 'Belum ada data.'}</div>;
    }

    const activate = (event: KeyboardEvent<HTMLTableRowElement>, row: T) => {
        if (!onRowClick) {
            return;
        }

        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            onRowClick(row);
        }
    };

    return (
        <>
            <div className="hidden overflow-hidden rounded-card border border-outline bg-surface md:block">
                <table className="w-full border-collapse text-table">
                    {caption ? <caption className="sr-only">{caption}</caption> : null}
                    <thead className="bg-surface-muted">
                        <tr>
                            {columns.map((column) => (
                                <th
                                    key={column.key}
                                    scope="col"
                                    className={`px-4 py-2.5 text-label font-medium text-text ${
                                        column.align === 'right' || column.money ? 'text-right' : 'text-left'
                                    }`}
                                >
                                    {column.header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr
                                key={rowKey(row)}
                                onClick={onRowClick ? () => onRowClick(row) : undefined}
                                onKeyDown={onRowClick ? (event) => activate(event, row) : undefined}
                                tabIndex={onRowClick ? 0 : undefined}
                                className={`border-t border-outline ${
                                    onRowClick ? 'cursor-pointer hover:bg-surface-muted' : ''
                                }`}
                            >
                                {columns.map((column) => (
                                    <td
                                        key={column.key}
                                        className={`px-4 py-3 align-top text-text ${
                                            column.align === 'right' || column.money
                                                ? 'text-right tabular-nums'
                                                : 'text-left'
                                        }`}
                                    >
                                        {cellValue(column, row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <ul className="flex flex-col gap-3 md:hidden" aria-label={caption}>
                {rows.map((row) => (
                    <li
                        key={rowKey(row)}
                        onClick={onRowClick ? () => onRowClick(row) : undefined}
                        className={`rounded-card border border-outline bg-surface p-4 ${
                            onRowClick ? 'cursor-pointer' : ''
                        }`}
                    >
                        {onRowClick ? (
                            <button
                                type="button"
                                onClick={(event) => {
                                    event.stopPropagation();
                                    onRowClick(row);
                                }}
                                className="flex w-full flex-col gap-1 text-left"
                            >
                                {columns.map((column, index) => (
                                    <span
                                        key={column.key}
                                        className={
                                            index === 0
                                                ? 'break-words text-body font-semibold text-text'
                                                : `flex justify-between gap-3 text-table ${
                                                      column.align === 'right' || column.money
                                                          ? 'tabular-nums'
                                                          : ''
                                                  }`
                                        }
                                    >
                                        {index === 0 ? (
                                            cellValue(column, row)
                                        ) : (
                                            <>
                                                <span className="text-text-muted">{column.header}</span>
                                                <span
                                                    className={
                                                        column.align === 'right' || column.money
                                                            ? 'text-right tabular-nums'
                                                            : 'text-right'
                                                    }
                                                >
                                                    {cellValue(column, row)}
                                                </span>
                                            </>
                                        )}
                                    </span>
                                ))}
                            </button>
                        ) : (
                            <div className="flex flex-col gap-1">
                                {columns.map((column, index) => (
                                    <div
                                        key={column.key}
                                        className={
                                            index === 0
                                                ? 'break-words text-body font-semibold text-text'
                                                : 'flex justify-between gap-3 text-table'
                                        }
                                    >
                                        {index === 0 ? (
                                            cellValue(column, row)
                                        ) : (
                                            <>
                                                <span className="text-text-muted">{column.header}</span>
                                                <span
                                                    className={
                                                        column.align === 'right' || column.money
                                                            ? 'text-right tabular-nums'
                                                            : 'text-right'
                                                    }
                                                >
                                                    {cellValue(column, row)}
                                                </span>
                                            </>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        </>
    );
}
