<template>
    <div>

        <!-- Summary cards -->
        <div class="row g-3 mb-3">
            <div v-for="card in summaryCards" :key="card.title" class="col-sm-6 col-xl-3">
                <div class="acct-stat-card">
                    <div class="acct-stat-icon"><i :class="card.icon"></i></div>
                    <div>
                        <p class="acct-stat-label">{{ card.title }}</p>
                        <h4 class="acct-stat-value">{{ card.value }}</h4>
                        <p class="acct-stat-note">{{ card.description }}</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filter bar -->
        <div class="library-card mb-3">
            <div class="library-card-body py-2">
                <div class="acct-filter-bar">
                    <div class="acct-filter-field">
                        <label class="acct-filter-label">As Of Date</label>
                        <input v-model="asOf" type="date" class="acct-filter-input" />
                    </div>
                    <div class="acct-filter-field">
                        <label class="acct-filter-label">Search</label>
                        <input v-model="keyword" type="text" class="acct-filter-input acct-filter-input-wide" placeholder="Supplier, received no., PO..." />
                    </div>
                    <div class="acct-filter-actions">
                        <button type="button" class="acct-btn-secondary" @click="clearFilter">Clear</button>
                        <button type="button" class="acct-btn-primary" @click="applyFilter">Apply</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Not ready -->
        <div v-if="!dataReady" class="acct-empty-notice">
            <i class="ri-information-line"></i>
            Inventory receiving tables are not ready yet.
        </div>

        <template v-else>
            <!-- Aging Summary by Supplier -->
            <div class="library-card mb-3">
                <div class="library-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="header-icon"><i class="ri-building-2-line"></i></div>
                            <div>
                                <h4 class="header-title mb-0">Aging Summary by Supplier</h4>
                                <p class="header-subtitle mb-0">Outstanding payable balances split by days since receiving.</p>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="info-chip">As of {{ filters.as_of }}</span>
                            <div class="export-dropdown">
                                <button class="export-btn" @click="exportOpen = !exportOpen">
                                    <i class="ri-download-2-line"></i> Export
                                    <i class="ri-arrow-down-s-line"></i>
                                </button>
                                <div v-if="exportOpen" class="export-menu">
                                    <a :href="exportUrl('excel')" class="export-item" @click="exportOpen = false">
                                        <i class="ri-file-excel-2-line"></i> Excel (.xlsx)
                                    </a>
                                    <a :href="exportUrl('pdf')" class="export-item" @click="exportOpen = false">
                                        <i class="ri-file-pdf-line"></i> PDF
                                    </a>
                                </div>
                            </div>
                        </div>
                </div>
                <div class="library-card-body p-0">
                    <div v-if="agingRows.length === 0" class="empty-state">
                        <i class="ri-checkbox-circle-line"></i>
                        <p class="mb-1">No outstanding payables</p>
                        <small>All receiving records are fully paid or no records exist yet.</small>
                    </div>
                    <div v-else class="table-responsive">
                        <table class="table ar-table mb-0">
                            <thead>
                                <tr>
                                    <th>Supplier</th>
                                    <th class="text-center">Records</th>
                                    <th class="text-end bucket-current">Current</th>
                                    <th class="text-end bucket-mild">1–30 days</th>
                                    <th class="text-end bucket-moderate">31–60 days</th>
                                    <th class="text-end bucket-serious">61–90 days</th>
                                    <th class="text-end bucket-critical">90+ days</th>
                                    <th class="text-end">Total Outstanding</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in pagedAgingRows" :key="row.supplier_id" :class="{ 'has-overdue': row.has_overdue }">
                                    <td class="fw-semibold">{{ row.supplier_name }}</td>
                                    <td class="text-center">
                                        <span class="count-chip">{{ row.record_count }}</span>
                                    </td>
                                    <td class="text-end">{{ row.current }}</td>
                                    <td class="text-end">{{ row.days_1_30 }}</td>
                                    <td class="text-end">{{ row.days_31_60 }}</td>
                                    <td class="text-end">{{ row.days_61_90 }}</td>
                                    <td class="text-end">{{ row.days_90_plus }}</td>
                                    <td class="text-end fw-bold">{{ row.total_outstanding }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <ClientPagination v-model="agingPage" :total="agingRows.length" :per-page="perPage" noun="suppliers" class="px-3" />
                </div>
            </div>

            <!-- Receiving Detail -->
            <div class="library-card">
                <div class="library-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="header-icon"><i class="ri-inbox-archive-line"></i></div>
                            <div>
                                <h4 class="header-title mb-0">Receiving Detail</h4>
                                <p class="header-subtitle mb-0">Open receiving records ordered by most overdue first.</p>
                            </div>
                        </div>
                        <span class="info-chip">{{ receivingRows.length }} open records</span>
                </div>
                <div class="library-card-body p-0">
                    <div v-if="receivingRows.length === 0" class="empty-state">
                        <i class="ri-checkbox-circle-line"></i>
                        <p class="mb-1">No open receiving records</p>
                    </div>
                    <div v-else class="table-responsive">
                        <table class="table ar-table mb-0">
                            <thead>
                                <tr>
                                    <th>Received No.</th>
                                    <th>Supplier</th>
                                    <th>Received Date</th>
                                    <th>Due Date</th>
                                    <th class="text-center">Days Out</th>
                                    <th>PO No.</th>
                                    <th class="text-end">Total Cost</th>
                                    <th class="text-end">Paid</th>
                                    <th class="text-end">Balance Due</th>
                                    <th class="text-center">Aging</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in pagedReceivingRows" :key="row.id">
                                    <td class="font-monospace">{{ row.received_no }}</td>
                                    <td>{{ row.supplier_name }}</td>
                                    <td>{{ row.received_date }}</td>
                                    <td>
                                        <span v-if="row.due_date">{{ row.due_date }}</span>
                                        <span v-else class="text-muted">—</span>
                                        <span v-if="row.is_past_due" class="overdue-chip">Past Due</span>
                                    </td>
                                    <td class="text-center">{{ row.days_out }}</td>
                                    <td>{{ row.po_number }}</td>
                                    <td class="text-end">{{ row.total_cost }}</td>
                                    <td class="text-end">{{ row.amount_paid }}</td>
                                    <td class="text-end fw-bold">{{ row.balance_due }}</td>
                                    <td class="text-center">
                                        <span class="aging-chip" :class="'bucket-' + row.bucket.replace('+', 'plus')">
                                            {{ agingLabel(row) }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <ClientPagination v-model="receivingPage" :total="receivingRows.length" :per-page="perPage" noun="records" class="px-3" />
                </div>
            </div>
        </template>

    </div>
</template>

<script>
import { router } from "@inertiajs/vue3";
import MainLayout from "@/Shared/Layouts/Main.vue";
import AccountingLayout from "@/Pages/Modules/Accounting/AccountingLayout.vue";
import ClientPagination from "@/Shared/Components/ClientPagination.vue";

export default {
    layout: [MainLayout, AccountingLayout],
    components: { ClientPagination },
    props: {
        stats:         Object,
        dataReady:     Boolean,
        summaryCards:  Array,
        agingRows:     { type: Array,  default: () => [] },
        receivingRows: { type: Array,  default: () => [] },
        filters:       { type: Object, default: () => ({}) },
    },
    data() {
        return {
            asOf:        this.filters?.as_of    || '',
            keyword:     this.filters?.keyword  || '',
            exportOpen:  false,
            perPage:       15,
            agingPage:     1,
            receivingPage: 1,
        };
    },
    computed: {
        pagedAgingRows() {
            const start = (this.agingPage - 1) * this.perPage;
            return this.agingRows.slice(start, start + this.perPage);
        },
        pagedReceivingRows() {
            const start = (this.receivingPage - 1) * this.perPage;
            return this.receivingRows.slice(start, start + this.perPage);
        },
    },
    methods: {
        applyFilter() {
            router.get('/accounting/accounts-payable', {
                as_of:   this.asOf    || undefined,
                keyword: this.keyword || undefined,
            }, { preserveScroll: true });
        },
        clearFilter() {
            this.asOf    = '';
            this.keyword = '';
            router.get('/accounting/accounts-payable', {}, { preserveScroll: true });
        },
        exportUrl(format) {
            const params = new URLSearchParams({ option: format });
            if (this.filters?.as_of)   params.set('as_of',   this.filters.as_of);
            if (this.filters?.keyword) params.set('keyword', this.filters.keyword);
            return '/accounting/accounts-payable?' + params.toString();
        },
        agingLabel(row) {
            if (row.bucket === 'current') return 'Current';
            return `${row.days_out}d out`;
        },
    },
};
</script>

<style scoped>
.info-chip {
    display: inline-flex;
    align-items: center;
    padding: 0.3rem 0.75rem;
    border-radius: 999px;
    background: var(--brt-c-f0f5f3);
    color: var(--brt-c-48665c);
    font-size: 0.75rem;
    font-weight: 700;
    border: 1px solid var(--brt-c-d1e4dc);
    white-space: nowrap;
}

.ar-table thead th {
    background: var(--brt-c-edf5f2);
    color: var(--brt-c-527267);
    font-size: 0.75rem;
    font-weight: 700;
    text-transform: uppercase;
    white-space: nowrap;
}
.ar-table tbody tr.has-overdue { background: #fffbf5; }
.ar-table tbody td { font-size: 0.85rem; vertical-align: middle; }

.bucket-current  { color: #166534; }
.bucket-mild     { color: #854d0e; }
.bucket-moderate { color: #9a3412; }
.bucket-serious  { color: #7f1d1d; }
.bucket-critical { color: #5b0f0f; }

.count-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 28px;
    padding: 2px 6px;
    border-radius: 999px;
    background: var(--brt-c-edf5f2);
    color: var(--brt-c-3d6b5f);
    font-size: 0.72rem;
    font-weight: 700;
    border: 1px solid var(--brt-c-c8e3da);
}

.aging-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 700;
    white-space: nowrap;
}
.aging-chip.bucket-current { background: #dcfce7; color: #166534; }
.aging-chip.bucket-1-30    { background: #fef3c7; color: #92400e; }
.aging-chip.bucket-31-60   { background: #fed7aa; color: #9a3412; }
.aging-chip.bucket-61-90   { background: #fee2e2; color: #991b1b; }
.aging-chip.bucket-90plus  { background: #fce7f3; color: #831843; }

.overdue-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    margin-left: 0.35rem;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 0.65rem;
    font-weight: 700;
    letter-spacing: 0.2px;
    color: #b91c1c;
    background: #fee2e2;
    border: 1px solid #fecaca;
    white-space: nowrap;
}

.empty-state {
    padding: 1.5rem;
    text-align: center;
    color: #648b74;
}
.empty-state i {
    font-size: 2rem;
    color: var(--brt-primary);
    display: block;
    margin-bottom: 0.5rem;
}

/* Export dropdown */
.export-dropdown { position: relative; }
.export-btn {
    display: inline-flex; align-items: center; gap: 0.35rem;
    padding: 0.38rem 0.8rem; border-radius: 8px; border: 1px solid var(--brt-border);
    background: #f7fbfa; color: var(--brt-c-335c52); font-size: 0.82rem; font-weight: 600;
    cursor: pointer; white-space: nowrap;
}
.export-btn:hover { background: var(--brt-c-edf5f2); }
.export-menu {
    position: absolute; right: 0; top: calc(100% + 4px); z-index: 100;
    background: #fff; border: 1px solid var(--brt-c-d1e4dc); border-radius: 10px;
    box-shadow: 0 4px 16px rgba(var(--brt-c-1c312d-rgb),0.10); min-width: 160px; overflow: hidden;
}
.export-item {
    display: flex; align-items: center; gap: 0.5rem;
    padding: 0.6rem 0.9rem; color: var(--brt-c-335c52); font-size: 0.84rem;
    text-decoration: none; transition: background 0.12s;
}
.export-item:hover { background: var(--brt-c-edf5f2); }
.export-item i { font-size: 1rem; }
</style>
