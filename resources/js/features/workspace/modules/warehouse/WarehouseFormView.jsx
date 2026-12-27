import { useCallback, useEffect, useMemo, useState } from 'react';

import ConfirmationModal from '@/components/ui/ConfirmationModal';
import ModuleFormTemplate from '@/components/ui/ModuleFormTemplate';
import {
    createBackendResource,
    deleteBackendResource,
    getBackendErrorMessage,
    updateBackendResource,
} from '@/features/workspace/backend/workspaceBackendApi';
import { executeCrudFormAction, rejectCrudFormAction } from '@/features/workspace/shared/crudFormActions';
import DockActionButton from '@/features/workspace/shared/DockActionButton';
import { TrashIcon } from '@/features/workspace/shared/Icons';
import { usePage } from '@inertiajs/react';
import {
    WarehouseAddressTab,
    WarehouseGeneralTab,
    WarehouseUsersTab,
} from './WarehouseSections';

function entryToFormValues(entry) {
    if (!entry) return {};
    return {
        name: entry.name ?? '',
        description: entry.description ?? '',
        responsiblePerson: entry.responsiblePerson ?? entry.responsible_person ?? '',
        isDamagedWarehouse: Boolean(entry.isDamagedWarehouse || entry.warehouse_type === 'damaged'),
        inactive: Boolean(entry.inactive || entry.is_active === false),
        allUsers: entry.allUsers ?? (entry.all_users !== false),
        street: entry.street ?? entry.branch?.street ?? '',
        city: entry.city ?? entry.branch?.city ?? '',
        postalCode: entry.postalCode ?? entry.postal_code ?? entry.branch?.postal_code ?? '',
        province: entry.province ?? entry.branch?.province ?? '',
        country: entry.country ?? entry.branch?.country ?? '',
        groupBranch: Array.isArray(entry.groupBranch)
            ? [...entry.groupBranch]
            : Array.isArray(entry.group_branch)
            ? [...entry.group_branch]
            : entry.branch?.name
            ? [entry.branch.name]
            : [],
        users: Array.isArray(entry.users) ? [...entry.users] : [],
    };
}

/**
 * Form view gudang.
 * Menerima `entry` lengkap dari WarehouseView (pola SalaryAllowance).
 * Sync via useEffect([entry]) – tidak ada race condition async fetch.
 */
export default function WarehouseFormView({
    config,
    entry,
    isDetailMode,
    activeLevel2Tab,
    onOpenContent,
    onOpenDetail,
    onCloseDetail,
    onRefresh,
    onPersist,
}) {
    const user = usePage()?.props?.auth?.user;
    const roleName = String(user?.role ?? '').trim().toLowerCase();

    const isSuperAdmin = useMemo(() => {
        if (!user) return true;
        if (!roleName) return true;
        return (
            roleName.includes('super') ||
            roleName.includes('admin') ||
            roleName.includes('pemilik') ||
            roleName.includes('owner') ||
            Boolean(user.is_super_admin || user.is_admin)
        );
    }, [user, roleName]);

    const warehouseAbility = user?.abilities?.['warehouses'] ?? null;
    const canCreate = isSuperAdmin || warehouseAbility?.create !== false;
    const canUpdate = isSuperAdmin || warehouseAbility?.update !== false;
    const canDelete = isSuperAdmin || warehouseAbility?.delete !== false;
    const canSave = isDetailMode ? canUpdate : canCreate;

    const filteredTabs = useMemo(() => {
        return (config.tabs ?? []).filter((tab) => {
            if (tab.id === 'warehouse-users') {
                return isSuperAdmin;
            }
            return true;
        });
    }, [config.tabs, isSuperAdmin]);

    const [activeTabId, setActiveTabId] = useState(filteredTabs?.[0]?.id ?? 'warehouse-general');
    const [values, setValues] = useState(() => entryToFormValues(entry));
    const [status, setStatus] = useState({ tone: '', message: '' });
    const [saving, setSaving] = useState(false);
    const [deleteConfirmationOpen, setDeleteConfirmationOpen] = useState(false);

    const serializedEntry = JSON.stringify(entry);
    useEffect(() => {
        setValues(entryToFormValues(entry));
        setStatus({ tone: '', message: '' });
        setDeleteConfirmationOpen(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [serializedEntry]);

    const activeTabInstanceId = activeLevel2Tab?.id;
    useEffect(() => {
        setActiveTabId(filteredTabs?.[0]?.id ?? 'warehouse-general');
    }, [activeTabInstanceId, filteredTabs]);

    const initialValues = useMemo(() => entryToFormValues(entry), [serializedEntry]);

    const [hasSaved, setHasSaved] = useState(false);

    const isDirty = useMemo(
        () => !hasSaved && JSON.stringify(values) !== JSON.stringify(initialValues),
        [values, initialValues, hasSaved],
    );

    const handleChange = useCallback((field, value) => {
        setValues((prev) => ({
            ...prev,
            [field]: value,
        }));
    }, []);



    const validationMessage = useMemo(() => {
        if (!values.name?.trim()) {
            return 'Nama Gudang wajib diisi.';
        }
        return '';
    }, [values.name]);

    const saveDisabled = saving || !canSave || Boolean(validationMessage);

    async function handleSave() {
        if (!canSave) {
            rejectCrudFormAction('Anda tidak memiliki hak akses untuk menyimpan data ini.', { setStatus });
            return;
        }

        if (validationMessage) {
            rejectCrudFormAction(validationMessage, {
                setStatus,
                fieldErrors: { name: validationMessage },
            });
            return;
        }

        await executeCrudFormAction({
            loadingMessage: isDetailMode ? 'Sedang memperbarui gudang.' : 'Sedang menyimpan gudang.',
            successMessage: isDetailMode ? 'Gudang berhasil diperbarui.' : 'Gudang berhasil dibuat.',
            setSaving,
            setStatus,
            execute: async () => {
                const payload = {
                    branch_id: entry.branchId ?? 1,
                    code: isDetailMode
                        ? entry.code
                        : 'WH-' + values.name.trim().replace(/\s+/g, '-').toUpperCase() + '-' + Date.now(),
                    name: values.name.trim(),
                    description: values.description ?? '',
                    responsible_person: values.responsiblePerson ?? '',
                    warehouse_type: values.isDamagedWarehouse ? 'damaged' : 'main',
                    is_active: !values.inactive,
                    street: values.street ?? '',
                    city: values.city ?? '',
                    postal_code: values.postalCode ?? '',
                    province: values.province ?? '',
                    country: values.country ?? '',
                    all_users: values.allUsers,
                    user_ids: values.allUsers
                        ? []
                        : (values.users || [])
                            .map((u) => (typeof u === 'object' && u !== null ? Number(u.id) : Number(u)))
                            .filter((id) => Number.isInteger(id) && id > 0),
                    expected_updated_at: entry?.updated_at ?? null,
                };

                const response = isDetailMode && entry.id
                    ? await updateBackendResource('warehouses', entry.id, payload)
                    : await createBackendResource('warehouses', payload);

                return response?.data ?? null;
            },
            getErrorMessage: (error) => getBackendErrorMessage(error),
            onSuccess: async (record) => {
                setHasSaved(true);
                if (isDetailMode && record && activeLevel2Tab?.id) {
                    window.dispatchEvent(
                        new CustomEvent('workspace:update-tab-label', {
                            detail: {
                                pageId: 'warehouse-master',
                                tabId: activeLevel2Tab.id,
                                label: record?.name ?? values?.name ?? '',
                            },
                        })
                    );
                }
                await onRefresh?.();
                if (record) {
                    onPersist?.(record);
                }
                if (!isDetailMode && record?.id) {
                    onOpenDetail?.({
                        recordId: String(record.id),
                        label: record.name ?? values.name.trim(),
                        tabLabel: record.name ?? values.name.trim(),
                    });
                    setValues(buildWarehouseFormValues(form, null));
                }
            },
        });
    }

    function requestDelete() {
        if (!entry.id || saving || !canDelete) return;
        setDeleteConfirmationOpen(true);
    }

    async function handleDelete() {
        if (!entry.id || !canDelete) return;
        await executeCrudFormAction({
            loadingMessage: 'Sedang menghapus gudang.',
            successMessage: 'Gudang berhasil dihapus.',
            setSaving,
            setStatus,
            onStart: () => setDeleteConfirmationOpen(false),
            execute: () => deleteBackendResource('warehouses', entry.id),
            getErrorMessage: (error) => getBackendErrorMessage(error),
            onSuccess: async () => {
                await onRefresh?.();
                window.dispatchEvent(new CustomEvent('workspace:close-tab', { detail: { tabId: activeLevel2Tab?.id } }));
                onOpenContent?.();
            },
        });
    }

    return (
        <ModuleFormTemplate
            form={{
                tabs: filteredTabs,
                saveLabel: config.saveLabel,
            }}
            activeTabId={activeTabId}
            setActiveTabId={setActiveTabId}
            status={status}
            saving={saving}
            saveDisabled={saveDisabled}
            onSave={handleSave}
            actionsSlot={
                isDetailMode && canDelete ? (
                    <DockActionButton
                        label={saving ? 'Memproses...' : (config.deleteLabel || 'Hapus Gudang')}
                        tone="danger"
                        icon={<TrashIcon className="h-8 w-8 sm:h-9 sm:w-9" />}
                        disabled={saving}
                        onClick={requestDelete}
                    />
                ) : null
            }
        >
            {activeTabId === 'warehouse-address' ? (
                <WarehouseAddressTab config={config} values={values} onChange={handleChange} />
            ) : activeTabId === 'warehouse-users' ? (
                <WarehouseUsersTab config={config} values={values} onChange={handleChange} isDetail={isDetailMode} />
            ) : (
                <WarehouseGeneralTab config={config} values={values} onChange={handleChange} isDetail={isDetailMode} />
            )}

            <ConfirmationModal
                open={deleteConfirmationOpen}
                onClose={() => setDeleteConfirmationOpen(false)}
                onConfirm={handleDelete}
                title="Konfirmasi"
                message={`Apakah Anda yakin akan melakukan penghapusan data:\n${values.name || values.code || 'gudang ini'}`}
                confirmLabel="Ya"
                cancelLabel="Batal"
                confirmVariant="primary"
                confirmLoading={saving}
            />
        </ModuleFormTemplate>
    );
}
