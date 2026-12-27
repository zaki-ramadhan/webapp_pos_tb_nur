import {
    createAttachmentDockAction,
    createDeleteDockAction,
    createDocumentDockAction,
    createMoreDockAction,
    createSaveDockAction,
} from '@/features/workspace/modules/shared/workspaceDockActions';
import {
    buildSalesDocumentRecord,
    mergeSalesDocumentConfigWithPage,
    sharedDetailDockActions,
} from '@/features/workspace/modules/sales-document/salesDocumentConfigCore';
import { parseNumericInput } from '@/features/workspace/backend/operationDocumentBackend';
import { buildTodayDisplayDate } from '@/features/workspace/shared/dateDefaults';

const todayDisplayDate = buildTodayDisplayDate();

const salesOrderTopActions = [
    {
        id: 'settings',
        label: 'Pengaturan',
        icon: 'settings',
        tone: 'outline',
    },
    {
        id: 'tips',
        label: 'Petunjuk',
        icon: 'idea',
        tone: 'warning',
    },
];

const salesOrderSectionTabs = [
    { id: 'details', label: 'Rincian Barang', icon: 'document' },
    { id: 'additional-info', label: 'Info lainnya', icon: 'info' },
    { id: 'additional-costs', label: 'Biaya Lainnya', icon: 'payment' },
    { id: 'order-info', label: 'Informasi Pesanan', icon: 'receipt' },
];

export const salesInvoiceSectionTabs = [
    { id: 'details', label: 'Rincian Barang', icon: 'document' },
    { id: 'additional-info', label: 'Info lainnya', icon: 'info' },
    { id: 'additional-costs', label: 'Biaya Lainnya', icon: 'payment' },
    { id: 'advance-payments', label: 'Uang Muka', icon: 'receipt' },
];

const salesOrderListColumns = [
    { id: 'statusIcon', label: '#', widthClassName: 'w-[38px]', align: 'center' },
    { id: 'number', label: 'Nomor', widthClassName: 'w-[200px]', align: 'left' },
    { id: 'date', label: 'Tanggal', widthClassName: 'w-[120px]', align: 'left' },
    { id: 'customerShort', label: 'Pelanggan', widthClassName: 'w-[180px]', align: 'left' },
    { id: 'notes', label: 'Keterangan', widthClassName: 'w-[52%]', align: 'left' },
    { id: 'status', label: 'Status', widthClassName: 'w-[170px]', align: 'left' },
    { id: 'total', label: 'Total', widthClassName: 'w-[150px]', align: 'right' },
];

const salesOrderItemColumns = [
    { id: 'name', label: 'Nama Barang', widthClassName: 'w-[54%]', align: 'left' },
    { id: 'code', label: 'Kode Barang', widthClassName: 'w-[115px]', align: 'center' },
    { id: 'quantity', label: 'Kuantitas', widthClassName: 'w-[92px]', align: 'right' },
    { id: 'unit', label: 'Satuan', widthClassName: 'w-[84px]', align: 'center' },
    { id: 'price', label: '@Harga', widthClassName: 'w-[118px]', align: 'right' },
    { id: 'discount', label: 'Diskon', widthClassName: 'w-[82px]', align: 'right' },
    { id: 'total', label: 'Total Harga', widthClassName: 'w-[126px]', align: 'right' },
];

const salesOrderCostColumns = [
    { id: 'name', label: 'Nama Biaya', widthClassName: 'w-[70%]', align: 'left' },
    { id: 'code', label: 'Kode Barang', widthClassName: 'w-[130px]', align: 'center' },
    { id: 'amount', label: 'Jumlah', widthClassName: 'w-[150px]', align: 'right' },
];

export const salesInvoiceAdvanceColumns = [
    { id: 'number', label: 'No. Faktur', widthClassName: 'w-[200px]', align: 'left' },
    { id: 'amount', label: 'Uang Muka', widthClassName: 'w-[180px]', align: 'right' },
    { id: 'notes', label: 'Keterangan', widthClassName: 'w-[58%]', align: 'left' },
];

export const salesInvoiceListColumns = [
    { id: 'number', label: 'Nomor', widthClassName: 'w-[190px]', align: 'left' },
    { id: 'date', label: 'Tanggal', widthClassName: 'w-[120px]', align: 'left' },
    { id: 'customerShort', label: 'Pelanggan', widthClassName: 'w-[190px]', align: 'left' },
    { id: 'notes', label: 'Keterangan', widthClassName: 'w-[48%]', align: 'left' },
    { id: 'status', label: 'Status', widthClassName: 'w-[150px]', align: 'left' },
    { id: 'shippingStatusLabel', label: 'Pengiriman', widthClassName: 'w-[130px]', align: 'left' },
    { id: 'age', label: 'Umur (hr)', widthClassName: 'w-[100px]', align: 'right' },
    { id: 'total', label: 'Total', widthClassName: 'w-[160px]', align: 'right' },
];

const salesOrderDraft = {
    customer: [],
    entryDate: todayDisplayDate,
    autoNumber: true,
    numberingType: 'Pesanan Penjualan',
    documentNumber: '',
    currency: '',
    itemSearch: '',
    items: [],
    itemCountLabel: 'Rincian Barang',
    purchaseOrderNumber: '',
    address: '',
    notes: '',
    taxEnabled: false,
    taxIncluded: false,
    shippingDate: todayDisplayDate,
    costSearch: '',
    additionalCosts: [],
    summary: [],
    processedBy: null,
    approvalStamp: '',
    processStamp: '',
    showProcessButton: false,
    processDisabled: false,
    subtotal: '0',
    discountValue: '0',
    discountPrefix: '',
    taxLabel: '',
    taxValue: '',
    total: '0',
    saveTone: 'primary',
    dockActions: [
        createSaveDockAction(),
        createDocumentDockAction(),
        createAttachmentDockAction({ itemId: 'upload', itemLabel: 'Tambah lampiran' }),
        createMoreDockAction({ itemId: 'duplicate', itemLabel: 'Duplikasi pesanan' }),
    ],
};

const defaultSalesOrderConfig = {
    topActions: salesOrderTopActions,
    labels: {
        customer: 'Dipesan oleh',
        entryDate: 'Tanggal',
        documentNumber: 'No. Pesanan',
        purchaseOrderNumber: 'No. PO',
        address: 'Alamat',
        notes: 'Keterangan',
        tax: 'Pajak',
        shippingDate: 'Tgl Pengiriman',
        shippingMethod: 'Pengiriman',
        fob: 'FOB',
    },
    numberingOptions: ['Pesanan Penjualan'],
    table: {
        createLabel: 'Tambah Pesanan Penjualan',
        refreshLabel: 'Muat ulang',
        filterButtonLabel: 'Filter lanjutan',
        searchPlaceholder: 'Cari data...',
        pageValue: '12',
        columns: salesOrderListColumns,
        rows: [],
        resourceName: 'sales-orders',
        filters: [
            { id: 'date', rowKey: 'date', options: [{ value: 'all', label: 'Tanggal: Semua' }, { value: '10/02/2017', label: 'Tanggal: 10/02/2017' }] },
            { id: 'customer', rowKey: 'customer', options: [{ value: 'all', label: 'Dipesan oleh: Semua' }, { value: 'Abadi Phone Center', label: 'Dipesan oleh: Abadi Phone Center' }] },
            { id: 'status', rowKey: 'status', options: [{ value: 'all', label: 'Status: Semua' }, { value: 'Terproses', label: 'Status: Terproses' }, { value: 'Sebagian diproses', label: 'Status: Sebagian diproses' }, { value: 'Menunggu diproses', label: 'Status: Menunggu diproses' }] },
            { id: 'printed', rowKey: 'printedStatus', options: [{ value: 'all', label: 'Sudah dicetak: Semua' }, { value: 'printed', label: 'Sudah dicetak: Ya' }, { value: 'unprinted', label: 'Sudah dicetak: Tidak' }] },
        ],
        downloadItems: [{ id: 'download-excel', label: 'Unduh Excel' }, { id: 'download-pdf', label: 'Unduh PDF' }],
        printItems: [{ id: 'print-list', label: 'Cetak daftar pesanan' }],
        settingsItems: [{ id: 'arrange-columns', label: 'Atur kolom' }],
    },
    sectionTabs: salesOrderSectionTabs,
    itemSearchResource: 'products',
    itemSearchPlaceholder: 'Cari/Pilih Barang...',
    itemSectionTitle: 'Rincian Barang',
    itemTable: {
        columns: salesOrderItemColumns,
        emptyLabel: 'Belum ada data',
        minWidthClassName: 'min-w-[1280px]',
    },
    additionalInfoTitle: 'Info lainnya',
    taxInfoTitle: 'Info Pajak',
    shippingInfoTitle: 'Info Pengiriman',
    extraInfoTitle: 'Info Tambahan',
    additionalCostsTitle: 'Biaya Lainnya',
    costSearchPlaceholder: 'Cari/Pilih Akun Perkiraan...',
    costTable: {
        columns: salesOrderCostColumns,
        emptyLabel: 'Belum ada data',
        minWidthClassName: 'min-w-[980px]',
    },
    orderInfoTitle: 'Informasi Pesanan',
    processedByTitle: 'Diproses Oleh',
    takeButtonLabel: 'Ambil',
    processButtonLabel: 'Proses',
    draft: salesOrderDraft,
    detailRecords: {},
};

const salesInvoiceTableRows = [];

const salesInvoiceDraft = {
    ...salesOrderDraft,
    showProcessButton: true,
    processDisabled: true,
    numberingType: 'Faktur Penjualan',
    shippingDate: todayDisplayDate,
    preInvoice: false,
    contacts: [],
    taxInvoiceDate: '',
    taxTransactionType: 'Faktur Pajak',
    taxDetailTransaction: '01 - Bukan Pemungut PPN (legacy)',
    taxPayerMode: 'Auto',
    taxPayerNumber: '',
    taxPayerName: '',
    taxIdTku: '',
    taxInvoiceNumber: '',
    advancePaymentSearch: '',
    advancePayments: [],
    invoiceSource: 'Uang Muka',
    invoiceSourceReferences: [],
    dockActions: [
        createSaveDockAction(),
        createDocumentDockAction(),
        createAttachmentDockAction({ itemId: 'upload', itemLabel: 'Tambah lampiran' }),
        createMoreDockAction({ itemId: 'smartlink', itemLabel: 'Kelola e-payment' }),
    ],
};

const salesInvoiceDetailRecords = {};

export const defaultSalesInvoiceConfig = {
    ...defaultSalesOrderConfig,
    showProcessButton: true,
    showProcessButtonOnCreate: true,
    hideFilterButton: true,
    hideImportButton: true,
    hideItemImportButton: true,
    labels: {
        ...defaultSalesOrderConfig.labels,
        customer: 'Pelanggan',
        documentNumber: 'No. Faktur',
        preInvoice: 'Faktur Dimuka',
        contact: 'Kontak',
    },
    numberingOptions: ['Faktur Penjualan'],
    table: {
        ...defaultSalesOrderConfig.table,
        createLabel: 'Tambah Faktur Penjualan',
        rows: salesInvoiceTableRows,
        pageValue: '54',
        columns: salesInvoiceListColumns,
        searchPlaceholder: 'Cari data...',
        resourceName: 'sales-invoices',
        filters: [
            { id: 'date', rowKey: 'date', options: [{ value: 'all', label: 'Tanggal: Semua' }, { value: '10/02/2017', label: 'Tanggal: 10/02/2017' }] },
            { id: 'customer', rowKey: 'customer', options: [{ value: 'all', label: 'Pelanggan: Semua' }, { value: 'Abadi Phone Center', label: 'Pelanggan: Abadi Phone Center' }] },
            { id: 'status', rowKey: 'status', options: [{ value: 'all', label: 'Status: Semua' }, { value: 'Belum Lunas', label: 'Status: Belum Lunas' }, { value: 'Lunas', label: 'Status: Lunas' }] },
            { id: 'printed', rowKey: 'printedStatus', options: [{ value: 'all', label: 'Sudah dicetak: Semua' }, { value: 'printed', label: 'Sudah dicetak: Ya' }, { value: 'unprinted', label: 'Sudah dicetak: Tidak' }] },
        ],
        printItems: [{ id: 'print-list', label: 'Cetak daftar faktur' }],
    },
    sectionTabs: salesInvoiceSectionTabs,
    additionalInfoTitle: 'Info lainnya',
    showPaymentTerms: true,
    advancePaymentTitle: 'Uang Muka',
    advancePaymentSearchPlaceholder: 'Cari/Pilih...',
    advancePaymentSearchResource: 'sales-deposits',
    advancePaymentTable: {
        columns: salesInvoiceAdvanceColumns,
        emptyLabel: 'Belum ada data',
        minWidthClassName: 'min-w-[760px]',
    },
    orderInfoTitle: 'Informasi Faktur',
    processedByTitle: 'Uang Muka Terpakai/Retur',
    processedByEmptyLabel: 'Belum ada data.',
    showSummarySecondarySection: false,
    showPreInvoiceOption: false,
    showContactField: false,
    showAddressPinButton: true,
    showFobInShippingInfo: false,
    taxInfoMode: 'invoice',
    itemModal: {
        enabled: true,
    },
    hideAddItemButton: true,
    showHeaderTakeButton: false,
    draft: salesInvoiceDraft,
    detailRecords: salesInvoiceDetailRecords,
};

export function buildSalesInvoiceConfig(pageConfig = {}) {
    return mergeSalesDocumentConfigWithPage(defaultSalesInvoiceConfig, pageConfig);
}

export const salesInvoiceDetailDockActions = [
    createSaveDockAction({ tone: 'muted', items: [] }),
    createDocumentDockAction(),
    createAttachmentDockAction(),
    createMoreDockAction(),
    createDeleteDockAction(),
];

export function buildSalesInvoiceRecord(row = {}) {
    const record = buildSalesDocumentRecord(row, salesInvoiceDraft, salesInvoiceDetailRecords, {
        customerPrefix: '[CSBY-0005]',
        includeAdvanceSummary: false,
        includePrintedSummary: true,
        dockActions: salesInvoiceDetailDockActions,
        approvalStamp: 'DISETUJUI',
        processStamp: 'BELUM\nLUNAS',
        taxLabel: 'PPN 10%',
        taxValue: 'Rp 0',
    });

    const rawStatus = row.rawStatus ?? row.status ?? row.__backendRecord?.status ?? record.status ?? record.rawStatus;
    const normalizedStatus = String(rawStatus ?? '').trim().toLowerCase();
    const total = parseNumericInput(row.total ?? row.total_amount ?? record.total ?? record.total_amount);
    const paid = parseNumericInput(row.paid_amount ?? row.paidAmount ?? record.paid_amount ?? record.paidAmount);
    const outstanding = row.outstanding_amount !== undefined && row.outstanding_amount !== null
        ? parseNumericInput(row.outstanding_amount)
        : (row.outstandingAmount !== undefined && row.outstandingAmount !== null
            ? parseNumericInput(row.outstandingAmount)
            : (record.outstandingAmount !== undefined && record.outstandingAmount !== null
                ? parseNumericInput(record.outstandingAmount)
                : Math.max(0, total - paid)));

    const isPaid = normalizedStatus === 'lunas' || normalizedStatus === 'paid' || (total > 0 && outstanding <= 0.01);

    return {
        ...record,
        status: isPaid ? 'Lunas' : (paid > 0 && outstanding > 0.01 ? 'Sebagian' : 'Belum Lunas'),
        rawStatus: rawStatus ?? (isPaid ? 'Lunas' : 'Belum Lunas'),
        processDisabled: isPaid,
        processStamp: isPaid ? 'LUNAS' : 'BELUM\nLUNAS',
        processStampTone: isPaid ? 'green' : 'gray',
        paidAmount: paid,
        outstandingAmount: outstanding,
    };
}
