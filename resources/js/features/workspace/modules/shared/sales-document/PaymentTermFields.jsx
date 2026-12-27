import { TransactionFieldLabel } from '@/features/workspace/modules/shared/TransactionWorkspaceShared';
import {
    PAYMENT_TERM_OPTIONS,
    findPaymentTerm,
    formatIsoToDisplay,
    formatToIsoDate,
    resolveDueDateDisplay,
} from '@/features/workspace/shared/paymentTerms';

/**
 * Optional payment term selector and due-date picker for sales/purchase invoices.
 */
export default function PaymentTermFields({ values, setValues }) {
    const paymentTerm = values.paymentTerm ?? '';
    const showDueDate = Boolean(paymentTerm) && paymentTerm !== 'cicilan';
    const dueDateIso = formatToIsoDate(values.dueDate);

    function handleTermChange(event) {
        const nextTerm = event.target.value;
        const term = findPaymentTerm(nextTerm);
        setValues?.((current) => {
            if (!nextTerm) {
                return { ...current, paymentTerm: '', dueDate: '' };
            }
            if (term && term.days !== null) {
                return {
                    ...current,
                    paymentTerm: nextTerm,
                    dueDate: resolveDueDateDisplay(nextTerm, current.entryDate),
                };
            }
            if (nextTerm === 'cicilan') {
                return { ...current, paymentTerm: nextTerm, dueDate: '' };
            }
            return {
                ...current,
                paymentTerm: nextTerm,
                dueDate: current.dueDate || current.entryDate || '',
            };
        });
    }

    function handleDueDateChange(event) {
        const nextIso = event.target.value;
        setValues?.((current) => ({
            ...current,
            paymentTerm: nextIso ? 'manual' : '',
            dueDate: nextIso ? formatIsoToDisplay(nextIso) : '',
        }));
    }

    return (
        <>
            <div className="grid gap-y-2 sm:grid-cols-[170px_minmax(0,1fr)] sm:items-center sm:gap-x-4">
                <TransactionFieldLabel label="Syarat Pembayaran" />
                <select
                    name="paymentTerm"
                    value={paymentTerm}
                    onChange={handleTermChange}
                    className="h-[34px] w-full rounded-[4px] border border-ui-border bg-white px-2.5 text-xs sm:text-sm text-brand-dark outline-none focus:border-input-focus focus:ring-2 focus:ring-input-focus/20"
                >
                    <option value="">-- Pilih Syarat Pembayaran --</option>
                    {PAYMENT_TERM_OPTIONS.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label} — {option.description}
                        </option>
                    ))}
                </select>
            </div>

            {showDueDate ? (
                <div className="grid gap-y-2 sm:grid-cols-[170px_minmax(0,1fr)] sm:items-center sm:gap-x-4">
                    <TransactionFieldLabel label="Jatuh Tempo" />
                    <input
                        type="date"
                        name="dueDate"
                        value={dueDateIso}
                        onChange={handleDueDateChange}
                        className="h-[34px] w-full rounded-[4px] border border-ui-border bg-white px-2.5 text-xs sm:text-sm text-brand-dark outline-none focus:border-input-focus focus:ring-2 focus:ring-input-focus/20"
                    />
                </div>
            ) : null}
        </>
    );
}

