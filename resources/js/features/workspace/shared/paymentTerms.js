/**
 * Single source of truth for invoice payment terms matching Accurate Online.
 */
export const PAYMENT_TERM_OPTIONS = [
    { value: 'cod', label: 'C.O.D', description: 'Tunai saat pengantaran (C.O.D)', days: 0 },
    { value: 'cicilan', label: 'Cicilan', description: 'Pembayaran dilakukan secara mencicil', days: null },
    { value: 'manual', label: 'Set Manual', description: 'Set syarat pembayaran manual', days: null },
    { value: 'net_7', label: 'net 7', description: 'Jatuh Tempo 7 Hari', days: 7 },
    { value: 'net_15', label: 'net 15', description: 'Jatuh Tempo 15 Hari', days: 15 },
    { value: 'net_30', label: 'net 30', description: 'Jatuh Tempo 30 Hari', days: 30 },
    { value: 'net_45', label: 'net 45', description: 'Jatuh Tempo 45 Hari', days: 45 },
    { value: 'net_60', label: 'net 60', description: 'Jatuh Tempo 60 Hari', days: 60 },
];

export function findPaymentTerm(value) {
    return PAYMENT_TERM_OPTIONS.find((opt) => opt.value === value) ?? null;
}

function parseFlexibleDate(dateStr) {
    const raw = String(dateStr ?? '').trim();
    if (!raw) return null;

    const dmy = raw.match(/^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$/);
    if (dmy) {
        return new Date(Number(dmy[3]), Number(dmy[2]) - 1, Number(dmy[1]));
    }

    const iso = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (iso) {
        return new Date(Number(iso[1]), Number(iso[2]) - 1, Number(iso[3]));
    }

    const parsed = new Date(raw);
    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

export function formatIsoToDisplay(isoStr) {
    const d = parseFlexibleDate(isoStr);
    if (!d) return '';
    const day = String(d.getDate()).padStart(2, '0');
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const year = d.getFullYear();
    return `${day}/${month}/${year}`;
}

export function formatToIsoDate(dateStr) {
    const d = parseFlexibleDate(dateStr);
    if (!d) return '';
    const day = String(d.getDate()).padStart(2, '0');
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const year = d.getFullYear();
    return `${year}-${month}-${day}`;
}

/**
 * Computes display due date (`DD/MM/YYYY`) for fixed-day payment terms.
 * Returns empty string for empty, manual, or installment terms.
 */
export function resolveDueDateDisplay(termValue, entryDate) {
    const term = findPaymentTerm(termValue);
    if (!term || term.days === null) return '';

    const base = parseFlexibleDate(entryDate) ?? new Date();
    const target = new Date(base.getFullYear(), base.getMonth(), base.getDate() + term.days);
    const day = String(target.getDate()).padStart(2, '0');
    const month = String(target.getMonth() + 1).padStart(2, '0');
    const year = target.getFullYear();
    return `${day}/${month}/${year}`;
}

