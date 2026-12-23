import { useRef } from 'react';

import { LoadingIcon, SearchIcon } from '@/features/workspace/shared/Icons';
import { LookupChip } from '@/features/workspace/shared/LookupPrimitives';

export default function ChipLookupField({
    value = '',
    values = null,
    placeholder = '',
    searchLabel = 'Cari',
    onRemove = null,
    className = '',
    contentClassName = '',
    chipClassName = '',
    heightClassName = 'h-[40px]',
    disabled = false,
    error = false,
    loading = false,
    searching = false,
    id,
    onSearch,
    contentRef = null,
    containerRef = null,
}) {
    const internalContentRef = useRef(null);
    const searchButtonRef = useRef(null);
    const resolvedContentRef = containerRef || contentRef || internalContentRef;
    const isSearching = Boolean(searching || loading);

    const items = Array.isArray(values)
        ? values.filter(Boolean)
        : value
          ? [value]
          : [];

    const hasItems = items.length > 0;
    const wrapperCursor = disabled || hasItems ? 'cursor-default' : 'cursor-pointer';

    const handleSearch = () => {
        if (!disabled) {
            onSearch?.();
        }
    };

    function handleWrapperClick(event) {
        if (disabled || hasItems) {
            return;
        }

        const target = event.target;

        if (
            target instanceof HTMLElement &&
            target.closest('button, a, input, select, textarea') !== null
        ) {
            return;
        }

        searchButtonRef.current?.focus();
        handleSearch();
    }

    return (
        <div
            ref={resolvedContentRef}
            onClick={hasItems ? undefined : handleWrapperClick}
            aria-invalid={error}
            className={`flex w-full items-center overflow-hidden rounded-md border transition-[border-color,box-shadow] duration-150 ${error ? 'border-red-500 focus-within:border-red-500 focus-within:shadow-input-error-focus' : 'border-[#BBBBBB] focus-within:border-[var(--color-input-focus)] focus-within:shadow-[0_0_0_3px_var(--color-input-focus-ring)]'} ${disabled ? 'bg-ui-bg-panel text-slate-400 cursor-default' : error ? `bg-red-500/5 ${wrapperCursor}` : `bg-white ${wrapperCursor}`} ${heightClassName} ${className}`.trim()}
        >
            <div className={`flex min-w-0 flex-1 flex-wrap items-center gap-2 pl-1.5 pr-2 py-1.5 ${wrapperCursor} ${contentClassName}`.trim()}>
                {items.length ? (
                    items.map((item) => (
                        <LookupChip
                            key={item}
                            label={item}
                            onClear={() => {
                                if (!disabled) {
                                    onRemove?.(item);
                                }
                            }}
                            disabled={disabled}
                            clearAriaLabel={`Hapus ${item}`}
                            className={chipClassName}
                        />
                    ))
                ) : (
                    <span className={`block truncate px-1 text-xs sm:text-sm ${error ? 'text-red-400' : 'text-disabled-border-t'}`.trim()}>{placeholder}</span>
                )}
            </div>

            <button
                ref={searchButtonRef}
                id={id}
                type="button"
                onClick={handleSearch}
                disabled={disabled}
                aria-label={searchLabel}
                className="inline-flex h-full w-10 shrink-0 items-center justify-center text-text-darkest disabled:cursor-default disabled:text-slate-300 disabled:pointer-events-none focus:outline-none cursor-pointer"
            >
                {isSearching ? (
                    <LoadingIcon className="h-5 w-5 animate-spin text-text-darkest" />
                ) : (
                    <SearchIcon className="h-5 w-5 text-text-darkest" />
                )}
            </button>
        </div>
    );
}
