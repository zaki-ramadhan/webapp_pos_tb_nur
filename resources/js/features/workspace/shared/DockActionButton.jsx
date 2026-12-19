import { usePage } from '@inertiajs/react';

import Spinner from '@/components/ui/Spinner';
import { isOwnerUser } from '@/features/workspace/backend/adapters/generalAdapters';
import { PAGE_ID_TO_RESOURCE_MAP } from '@/features/workspace/shared/toolbar/toolbarConstants';

export default function DockActionButton({
    label,
    icon,
    tone = 'primary',
    className = '',
    onClick,
    disabled = false,
    loading = false,
}) {
    let authUser = null;
    try {
        authUser = usePage()?.props?.auth?.user ?? null;
    } catch {
        // Fallback outside Inertia context
    }

    const activePageId = typeof window !== 'undefined' ? window.__activePageId : null;
    const resourceKey = activePageId ? (PAGE_ID_TO_RESOURCE_MAP[activePageId] ?? activePageId) : null;
    const resourceAbility = resourceKey
        ? (authUser?.abilities?.[resourceKey] ?? authUser?.abilities?.[activePageId] ?? null)
        : null;

    const isSaveButton = typeof label === 'string' && label.toLowerCase().includes('simpan');
    const isDeleteButton = typeof label === 'string' && label.toLowerCase().includes('hapus');
    const isPrivileged = isOwnerUser(authUser);

    const isAbilityForbidden = Boolean(
        !isPrivileged &&
        resourceAbility &&
        ((isDeleteButton && resourceAbility.delete === false) ||
            (isSaveButton && resourceAbility.create === false && resourceAbility.update === false)),
    );

    const isDisabled = disabled || loading || isAbilityForbidden;
    const resolvedTone = isSaveButton ? 'primary' : tone;

    let toneClassName = '';
    if (isDisabled) {
      // State dinonaktifkan

        toneClassName = 'border-disabled-border bg-tab-view-active-border-t text-disabled-border-t cursor-default opacity-55 shadow-none pointer-events-none';
    } else {
        if (resolvedTone === 'danger') {
            toneClassName = 'border-red-150 bg-red-100 text-red-450 hover:bg-red-150 active:bg-red-150 cursor-pointer';
        } else if (resolvedTone === 'muted') {
            toneClassName = 'border-disabled-border bg-tab-view-active-border-t text-disabled-border-t hover:bg-tab-view-active-border-t active:bg-tab-primary-inactive-hover-bg cursor-pointer';
        } else {
            toneClassName = 'border-brand-blue-darker bg-blue-570 text-white hover:bg-bg-import-action-hover active:bg-brand-blue-darker cursor-pointer';
        }
    }

    return (
        <button
            type="button"
            onClick={isDisabled ? undefined : onClick}
            disabled={isDisabled}
            aria-disabled={isDisabled}
            aria-label={label}
            className={`inline-flex h-12 w-[84px] shrink-0 items-center justify-center rounded-[8px] border transition sm:h-[54px] sm:w-[92px] md:h-[60px] md:w-[104px] shadow-dock-action ${toneClassName} ${className}`.trim()}
        >
            {loading ? (
                <Spinner className="h-8 w-8 text-current animate-spin" />
            ) : (
                icon
            )}
        </button>
    );
}
