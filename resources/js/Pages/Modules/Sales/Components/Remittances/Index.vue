<template>
    <div>
        <template v-if="currentView === 'list'">
            <div>
                <!-- Key money figures, standalone cards above the main card. -->
                <div class="col-md-12 mb-3">
                    <div class="remit-metrics">
                        <div class="cash-on-hand-card" v-if="isSalesRep">
                            <span class="cash-on-hand-label">Cash on Drawer</span>
                            <strong class="cash-on-hand-value">{{ formatCurrency(myHoldings.total_amount) }}</strong>
                            <span class="cash-on-hand-sub">{{ myHoldings.receipt_count }} unremitted receipt{{ myHoldings.receipt_count !== 1 ? 's' : '' }}</span>
                        </div>
                        <template v-else>
                            <div class="cash-on-hand-card cash-drawer-card" @click="openDrawerModal" role="button" title="View cash on drawer per rep">
                                <span class="cash-on-hand-label">Total Cash on Hand</span>
                                <strong class="cash-on-hand-value">{{ formatCurrency(metrics.total_cash_on_hand) }}</strong>
                                <span class="cash-on-hand-sub"><i class="ri-list-check-2"></i> View by rep</span>
                            </div>
                            <div class="cash-on-hand-card undeposited-card" @click="switchTab('undeposited')" title="View undeposited remittances">
                                <span class="cash-on-hand-label">Undeposited Cash</span>
                                <strong class="cash-on-hand-value">{{ formatCurrency(undepositedSummary.total_amount) }}</strong>
                                <span class="cash-on-hand-sub">{{ undepositedSummary.count }} liquidated remittance{{ undepositedSummary.count !== 1 ? 's' : '' }} awaiting deposit</span>
                            </div>
                        </template>
                    </div>
                </div>
                <div class="col-md-12 mb-4">
                    <div class="library-card">
                        <div class="library-card-header">
                                <div class="d-flex align-items-center gap-3">
                                    <!-- Only when opened from Review on the Approvals page. -->
                                    <Link v-if="backUrl" :href="backUrl" class="create-btn" title="Back to Approvals">
                                        <i class="ri-arrow-left-line"></i>
                                        <span>Approvals</span>
                                    </Link>
                                    <div class="header-icon">
                                        <i class="ri-shopping-cart-line fs-24"></i>
                                    </div>
                                    <div>
                                        <h4 class="header-title mb-1">Remittances</h4>
                                        <p class="header-subtitle mb-0">Manage remittances</p>
                                    </div>
                                </div>
                                <div class="header-actions">
                                    <button class="create-btn" @click="refresh" :disabled="loading" title="Refresh">
                                        <i class="ri-refresh-line" :class="{ spin: loading }"></i>
                                        <span>Refresh</span>
                                    </button>
                                    <div class="action-menu-wrap">
                                        <button class="create-btn action-menu-toggle" :class="{ open: menuOpen }"
                                                @click.stop="menuOpen = !menuOpen" title="Menu" aria-label="Menu">
                                            <i class="ri-menu-line"></i>
                                        </button>
                                        <template v-if="menuOpen">
                                            <div class="action-menu-backdrop" @click="menuOpen = false"></div>
                                            <div class="action-menu">
                                                <button type="button" class="action-menu-item" @click="showFieldModal = true; menuOpen = false">
                                                    <i class="ri-truck-line"></i> Cash in the Field
                                                </button>
                                                <button type="button" class="action-menu-item" @click="showSummaryModal = true; menuOpen = false">
                                                    <i class="ri-bar-chart-grouped-line"></i> Pending Collections
                                                </button>
                                                <button v-if="can('sales', 'remittances', 'encoder')" type="button"
                                                        class="action-menu-item action-menu-item--primary" @click="openCreate(); menuOpen = false">
                                                    <i class="ri-add-line"></i> Prepare Remittance
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                        </div>

                        <div class="library-card-body">
                            <!-- Search, location, status tabs and sort share one row; they
                                 wrap only when the screen is too narrow to hold them. -->
                            <div class="tabs-search-row">
                                <div class="tabs-section">
                                    <div class="filter-segment">
                                        <button :class="['filter-segment-btn', activeTab === 'for-verification' ? 'active' : '']" @click="switchTab('for-verification')">
                                            <i class="ri-shield-check-line"></i>
                                            <span>For Verification</span>
                                            <span v-if="activeTab === 'for-verification'" class="seg-count">{{ meta.total ?? 0 }}</span>
                                        </button>
                                        <button :class="['filter-segment-btn', activeTab === 'liquidated' ? 'active' : '']" @click="switchTab('liquidated')">
                                            <i class="ri-checkbox-circle-line"></i>
                                            <span>Liquidated</span>
                                            <span v-if="activeTab === 'liquidated'" class="seg-count">{{ meta.total ?? 0 }}</span>
                                        </button>
                                        <button :class="['filter-segment-btn', activeTab === 'disapproved' ? 'active' : '']" @click="switchTab('disapproved')">
                                            <i class="ri-close-circle-line"></i>
                                            <span>Disapproved</span>
                                            <span v-if="activeTab === 'disapproved'" class="seg-count">{{ meta.total ?? 0 }}</span>
                                        </button>
                                        <button v-if="!isSalesRep" :class="['filter-segment-btn', activeTab === 'undeposited' ? 'active' : '']" @click="switchTab('undeposited')">
                                            <i class="ri-time-line"></i>
                                            <span>Undeposited</span>
                                            <span v-if="activeTab === 'undeposited'" class="seg-count">{{ meta.total ?? 0 }}</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="search-section">
                                    <div class="row">
                                        <div class="col-md-3">
                                            <div class="search-wrapper">
                                                <i class="ri-search-line search-icon"></i>
                                                <input
                                                    type="text"
                                                    v-model="filter.keyword"
                                                    @input="debouncedSearch"
                                                    placeholder="Search remittance..."
                                                    class="search-input"
                                                >
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="search-wrapper">
                                                <i class="ri-map-pin-line search-icon"></i>
                                                <select v-model.number="filter.location_id" @change="fetch" class="search-input">
                                                    <option :value="null">All Locations</option>
                                                    <option v-for="location in dropdowns.locations" :key="location.value" :value="location.value">
                                                        {{ location.name }}
                                                    </option>
                                                </select>
                                            </div>
                                        </div>
                                    </div>
                                    <SortSelect v-model="sortOption" :fields="[{ field: 'remittance_no', label: 'Remittance no.' }, { field: 'remittance_date', label: 'Remittance date', type: 'date' }, { field: 'total_amount', label: 'Amount', type: 'number' }]" @change="fetch()" />
                                </div>
                            </div>

                            <div class="mt-3">
                                <div v-show="activeTab === 'for-verification'" class="table-responsive">
                                    <table class="table sales-table mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width:3%">#</th>
                                                <th class="text-center" style="width:15%">Remittance No.</th>
                                                <th class="text-center" style="width:15%">Date &amp; Time</th>
                                                <th class="text-end" style="width:15%">Amount</th>
                                                <th class="text-center" style="width:15%">Status</th>
                                                <th class="text-center" style="width:20%">Sales Rep</th>
                                                <th class="text-center" style="width:7%">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <TableLoadingRow v-if="loading" :colspan="7" message="Loading remittances..." />
                                            <template v-else>
                                            <tr v-if="openRemittance.length === 0">
                                                <td colspan="7">
                                                    <div class="sales-empty-state">
                                                        <i class="ri-inbox-line"></i>
                                                        <p>No open remittances found.</p>
                                                    </div>
                                                </td>
                                            </tr>
                                            <tr
                                                v-for="(item, index) in openRemittance"
                                                :key="item.id || index"
                                                class="cursor-pointer"
                                                @click="openView(item)"
                                            >
                                                <td>{{ index + 1 }}</td>
                                                <td class="text-center fw-semibold">{{ item.remittance_no || '-' }}</td>
                                                <td class="text-center">{{ formatDateTime(item.created_at) }}</td>
                                                <td class="text-end">{{ formatCurrency(item.total_amount) }}</td>
                                                <td class="text-center">
                                                    <span class="status-badge" :class="statusTone(item.status)">
                                                        {{ item.status?.name }}
                                                    </span>
                                                </td>
                                                <td class="text-center">{{ item.created_by?.fullname || '-' }}</td>
                                                <td class="text-center">
                                                    <button @click.stop="openView(item)" class="action-btn info" v-b-tooltip.hover title="View">
                                                        <i class="ri-eye-line"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>


                                <div v-show="activeTab === 'liquidated'" class="table-responsive">
                                    <table class="table sales-table mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width:3%">#</th>
                                                <th class="text-center" style="width:13%">Remittance No.</th>
                                                <th class="text-center" style="width:12%">Date &amp; Time</th>
                                                <th class="text-end" style="width:12%">Amount</th>
                                                <th class="text-center" style="width:18%">Sales Rep</th>
                                                <th class="text-center" style="width:15%">Bank Deposit</th>
                                                <th class="text-center" style="width:7%">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <TableLoadingRow v-if="loading" :colspan="7" message="Loading remittances..." />
                                            <template v-else>
                                            <tr v-if="liquidatedRemittance.length === 0">
                                                <td colspan="7">
                                                    <div class="sales-empty-state">
                                                        <i class="ri-inbox-line"></i>
                                                        <p>No liquidated remittances found.</p>
                                                    </div>
                                                </td>
                                            </tr>
                                            <tr
                                                v-for="(item, index) in liquidatedRemittance"
                                                :key="item.id || index"
                                                class="cursor-pointer"
                                                @click="openView(item)"
                                            >
                                                <td>{{ index + 1 }}</td>
                                                <td class="text-center fw-semibold">{{ item.remittance_no || '-' }}</td>
                                                <td class="text-center">{{ formatDateTime(item.created_at) }}</td>
                                                <td class="text-end">{{ formatCurrency(item.total_amount) }}</td>
                                                <td class="text-center">{{ item.created_by?.fullname || '-' }}</td>
                                                <td class="text-center">
                                                    <span v-if="item.is_deposited" class="deposit-status-chip deposited" :title="item.bank_deposit?.bank_name">
                                                        <i class="ri-checkbox-circle-fill"></i> {{ item.bank_deposit?.deposit_no }}
                                                    </span>
                                                    <span v-else-if="item.has_cash" class="deposit-status-chip pending">
                                                        <i class="ri-time-line"></i> Not yet deposited
                                                    </span>
                                                    <span v-else class="deposit-status-chip banked" title="A transfer reached the bank at verification — no cash deposit needed">
                                                        <i class="ri-bank-line"></i> Banked on verification
                                                    </span>
                                                </td>
                                                <td class="text-center">
                                                    <button @click.stop="openView(item)" class="action-btn info" v-b-tooltip.hover title="View">
                                                        <i class="ri-eye-line"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>

                                <div v-show="activeTab === 'disapproved'" class="table-responsive">
                                    <table class="table sales-table mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width:3%">#</th>
                                                <th class="text-center" style="width:15%">Remittance No.</th>
                                                <th class="text-center" style="width:15%">Date &amp; Time</th>
                                                <th class="text-end" style="width:15%">Amount</th>
                                                <th class="text-center" style="width:20%">Sales Rep</th>
                                                <th class="text-center" style="width:7%">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <TableLoadingRow v-if="loading" :colspan="6" message="Loading remittances..." />
                                            <template v-else>
                                            <tr v-if="disapprovedRemittance.length === 0">
                                                <td colspan="6">
                                                    <div class="sales-empty-state">
                                                        <i class="ri-inbox-line"></i>
                                                        <p>No disapproved remittances found.</p>
                                                    </div>
                                                </td>
                                            </tr>
                                            <tr
                                                v-for="(item, index) in disapprovedRemittance"
                                                :key="item.id || index"
                                                class="cursor-pointer"
                                                @click="openView(item)"
                                            >
                                                <td>{{ index + 1 }}</td>
                                                <td class="text-center fw-semibold">{{ item.remittance_no || '-' }}</td>
                                                <td class="text-center">{{ formatDateTime(item.created_at) }}</td>
                                                <td class="text-end">{{ formatCurrency(item.total_amount) }}</td>
                                                <td class="text-center">{{ item.created_by?.fullname || '-' }}</td>
                                                <td class="text-center">
                                                    <button @click.stop="openView(item)" class="action-btn info" v-b-tooltip.hover title="View">
                                                        <i class="ri-eye-line"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>

                                <div v-show="activeTab === 'undeposited'" class="table-responsive">
                                    <table class="table sales-table mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width:3%">#</th>
                                                <th class="text-center" style="width:15%">Remittance No.</th>
                                                <th class="text-center" style="width:15%">Date &amp; Time</th>
                                                <th class="text-end" style="width:15%">Amount</th>
                                                <th class="text-center" style="width:20%">Sales Rep</th>
                                                <th class="text-center" style="width:7%">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <TableLoadingRow v-if="loading" :colspan="6" message="Loading remittances..." />
                                            <template v-else>
                                            <tr v-if="undepositedRemittance.length === 0">
                                                <td colspan="6">
                                                    <div class="sales-empty-state">
                                                        <i class="ri-checkbox-circle-line"></i>
                                                        <p>Nothing awaiting deposit — all liquidated remittances have been banked.</p>
                                                    </div>
                                                </td>
                                            </tr>
                                            <tr
                                                v-for="(item, index) in undepositedRemittance"
                                                :key="item.id || index"
                                                class="cursor-pointer"
                                                @click="openView(item)"
                                            >
                                                <td>{{ index + 1 }}</td>
                                                <td class="text-center fw-semibold">{{ item.remittance_no || '-' }}</td>
                                                <td class="text-center">{{ formatDateTime(item.created_at) }}</td>
                                                <td class="text-end">{{ formatCurrency(item.total_amount) }}</td>
                                                <td class="text-center">{{ item.created_by?.fullname || '-' }}</td>
                                                <td class="text-center">
                                                    <button @click.stop="openView(item)" class="action-btn info" v-b-tooltip.hover title="View">
                                                        <i class="ri-eye-line"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <div class="px-3 pb-3">
                            <Pagination class="ms-2 me-2 mt-n1" v-if="meta" @fetch="fetch" :lists="lists.length" :links="links" :pagination="meta" />
                        </div>
                    </div>
                </div>
            </div>
            <Create @add="fetch" ref="create" />
        </template>

        <!-- Cash in the Field and Pending Collections open over the list as
             modals; the component's own Back button (@back) closes them. -->
        <div v-if="showFieldModal" class="modal-overlay active remit-view-overlay" @click.self="showFieldModal = false">
            <div class="remit-view-dialog">
                <FieldCollections :dropdowns="dropdowns" @back="showFieldModal = false" />
            </div>
        </div>

        <div v-if="showSummaryModal" class="modal-overlay active remit-view-overlay" @click.self="showSummaryModal = false">
            <div class="remit-view-dialog">
                <SummaryView @back="showSummaryModal = false" />
            </div>
        </div>

        <!-- A remittance opens over the list, like a payroll or a loan, so
             closing it returns to the same page, search and sort. -->
        <div v-if="selectedRemittance" class="modal-overlay active record-view-overlay"
            :class="{ 'is-fullscreen': viewFullscreen }" @click.self="closeView">
            <div class="record-view-dialog is-narrow" role="dialog" aria-modal="true">
                <div class="record-view-bar">
                    <span class="record-view-bar-title">
                        <i class="ri-safe-2-line"></i> Remittance {{ selectedRemittance.remittance_no }}
                    </span>
                    <div class="record-view-bar-actions">
                        <button type="button" class="window-btn" v-b-tooltip.hover
                            :title="viewFullscreen ? 'Exit full screen' : 'Full screen'"
                            @click="viewFullscreen = !viewFullscreen">
                            <i :class="viewFullscreen ? 'ri-fullscreen-exit-line' : 'ri-fullscreen-line'"></i>
                        </button>
                        <button type="button" class="window-btn window-btn-close" v-b-tooltip.hover title="Close" @click="closeView">
                            <i class="ri-close-line"></i>
                        </button>
                    </div>
                </div>
                <View
                    :item="selectedRemittance"
                    :dropdowns="dropdowns"
                    in-modal
                    @back="closeView"
                    @reload="handleViewReload"
                />
            </div>
        </div>

        <!-- Cash on Drawer by rep (admin): what the Total Cash on Hand figure
             is made of and whose drawer each peso sits in. -->
        <div v-if="showDrawerModal" class="modal-overlay active" @click.self="showDrawerModal = false">
            <div class="modal-container modal-md">
                <div class="modal-header">
                    <div class="d-flex align-items-center gap-2">
                        <div class="modal-header-icon"><i class="ri-wallet-3-line"></i></div>
                        <div>
                            <span class="drawer-modal-kicker">Total Cash on Hand · {{ formatCurrency(cashOnDrawer.total_amount) }}</span>
                            <h2>Cash on Drawer by Rep</h2>
                        </div>
                    </div>
                    <button type="button" class="close-btn" @click="showDrawerModal = false"><i class="ri-close-line"></i></button>
                </div>
                <div class="modal-body">
                    <div class="cash-drawer-row" v-for="rep in cashOnDrawer.reps" :key="rep.rep_id">
                        <span class="cash-drawer-rep">{{ rep.rep_name }}</span>
                        <span class="cash-drawer-amt">{{ formatCurrency(rep.total_amount) }}<small class="cash-drawer-count">{{ rep.receipt_count }}</small></span>
                    </div>
                    <div class="cash-drawer-row muted" v-if="cashOnDrawer.in_transit && cashOnDrawer.in_transit.receipt_count > 0">
                        <span class="cash-drawer-rep">With drivers / in transit</span>
                        <span class="cash-drawer-amt">{{ formatCurrency(cashOnDrawer.in_transit.total_amount) }}<small class="cash-drawer-count">{{ cashOnDrawer.in_transit.receipt_count }}</small></span>
                    </div>
                    <div class="cash-drawer-row muted" v-if="cashOnDrawer.unassigned && cashOnDrawer.unassigned.receipt_count > 0">
                        <span class="cash-drawer-rep">Unassigned / walk-in</span>
                        <span class="cash-drawer-amt">{{ formatCurrency(cashOnDrawer.unassigned.total_amount) }}<small class="cash-drawer-count">{{ cashOnDrawer.unassigned.receipt_count }}</small></span>
                    </div>
                    <div class="cash-drawer-empty" v-if="drawerBreakdownEmpty">No cash on hand right now.</div>
                    <div class="cash-drawer-total" v-if="!drawerBreakdownEmpty">
                        <span>Total Cash on Hand</span>
                        <span>{{ formatCurrency(cashOnDrawer.total_amount) }}</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import { statusTone } from '@/Shared/utils/statusTone.js';
import { listSortMixin } from '@/Shared/listSort.js';
import _ from 'lodash';
import Pagination from "@/Shared/Components/Pagination.vue";
import Create from './Modals/Create.vue';
import View from './View.vue';
import SummaryView from './SummaryView.vue';
import FieldCollections from './FieldCollections.vue';
import TableLoadingRow from '@/Shared/Components/TableLoadingRow.vue';
import { pollingMixin } from '@/Shared/polling.js';

export default {
    components: { Pagination, Create, View, SummaryView, FieldCollections, TableLoadingRow },
    mixins: [listSortMixin, pollingMixin],
    // backUrl is only set when this screen is opened on its own from the
    // Approvals page; inside the Sales page it is absent.
    props: ['dropdowns', 'backUrl'],
    data() {
        return {
            loading: false,
            menuOpen: false,
            showFieldModal: false,
            showSummaryModal: false,
            currentPageUrl: null,
            lists: [],
            meta: {},
            links: {},
            filter: {
                keyword: '',
                location_id: null,
                status: 'for-verification'
            },
            activeTab: 'for-verification',
            currentView: 'list',
            // Whether the remittance modal fills the screen. Kept between
            // remittances, so someone who prefers it large does not re-click.
            viewFullscreen: false,
            selectedRemittance: null,
            metrics: {
                total_remittances: 0,
                total_amount_remitted: 0,
                total_cash_on_hand: 0,
                today_remittances: 0,
                open_remittances: 0
            },
            myHoldings: {
                total_amount: 0,
                receipt_count: 0,
            },
            // Admin-only: what the single "Total Cash on Hand" figure is made
            // of, broken down by whose drawer the money is sitting in.
            cashOnDrawer: {
                reps: [],
                in_transit: { total_amount: 0, receipt_count: 0 },
                unassigned: { total_amount: 0, receipt_count: 0 },
                total_amount: 0,
            },
            showDrawerModal: false,
            undepositedSummary: {
                total_amount: 0,
                count: 0,
            }
        };
    },
    computed: {
        openRemittance() { return this.lists; },
        liquidatedRemittance() { return this.lists; },
        disapprovedRemittance() { return this.lists; },
        undepositedRemittance() { return this.lists; },
        // A user who also holds an admin-level sales role (e.g. Super Admin
        // stacked with Sales Rep, as happens with multi-role test accounts)
        // must still see everything — only a pure Sales Rep is restricted.
        isSalesRep() {
            const roles = this.$page.props.roles ?? [];
            const hasSalesAdmin = (this.$page.props.permissions?.sales?._module ?? []).includes('admin');
            return roles.includes('Sales Rep') && !!this.$page.props.user?.data?.employee_id && !hasSalesAdmin;
        },
        drawerBreakdownEmpty() {
            const d = this.cashOnDrawer || {};
            return (d.reps || []).length === 0
                && !(d.in_transit && d.in_transit.receipt_count > 0)
                && !(d.unassigned && d.unassigned.receipt_count > 0);
        },
    },
    created() {
        this.debouncedSearch = _.debounce(this.fetch, 500);
        this.fetch();
        if (this.isSalesRep) {
            this.fetchMyHoldings();
        } else {
            this.fetchMetrics();
            this.fetchUndepositedSummary();
            this.fetchCashOnDrawer();
        }
    },
    mounted() {
        this.startPolling(async () => {
            await this.fetch(this.currentPageUrl, { quiet: true });
            if (this.isSalesRep) {
                this.fetchMyHoldings();
            } else {
                this.fetchMetrics();
                this.fetchUndepositedSummary();
                this.fetchCashOnDrawer();
            }
        });
    },
    methods: {
        // Tone comes from what the status means — see Shared/utils/statusTone.js
        statusTone,

        switchTab(tab) {
            this.activeTab = tab;
            this.filter.status = tab;
            this.fetch();
        },
        formatCurrency(value) {
            if (!value && value !== 0) return '-';
            return '\u20B1' + Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },
        formatDateTime(value) {
            if (!value) return '-';

            const date = new Date(value);
            if (Number.isNaN(date.getTime())) return value;

            return date.toLocaleString(undefined, {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            });
        },
        fetch(page_url, { quiet = false } = {}) {
            // Pagination emits the next/prev link, which was previously accepted
            // and then ignored — every page button silently refetched page one.
            // Only a real URL string is a page to fetch: some callers (the
            // Create modal's @add fires `true`) pass a non-URL, which otherwise
            // became the request URL and failed silently, leaving the list stale.
            page_url = (typeof page_url === 'string' && page_url) ? page_url : '/remittances';
            this.currentPageUrl = page_url;

            if (!quiet) {
                this.loading = true;
            }
            return axios.get(page_url, {
                params: {
                    keyword: this.filter.keyword,
                    location_id: this.filter.location_id === null || this.filter.location_id === '' ? null : Number(this.filter.location_id),
                    status: this.filter.status,
                    count: 10,
                    ...this.sortParams, option: 'lists'
                }
            })
            .then(response => {
                if (response) {
                    this.lists = response.data.data;
                    this.meta = response.data.meta;
                    this.links = response.data.links;
                }
            })
            .catch(err => console.log(err))
            .finally(() => { if (!quiet) this.loading = false; });
        },
        openCreate() {
            this.$refs.create.show();
        },
        // Opens in the modal; the list stays where it is underneath.
        openView(item) {
            this.selectedRemittance = item;
        },
        closeView() {
            this.selectedRemittance = null;
        },
        handleViewReload() {
            const selectedId = this.selectedRemittance?.id;
            this.fetch().then(() => {
                if (!selectedId) {
                    this.closeView();
                    return;
                }

                const updated = this.lists.find(remittance => remittance.id === selectedId);
                if (updated) {
                    this.selectedRemittance = updated;
                } else {
                    this.closeView();
                }
            });
        },
        // Re-pull the list and the money figures on demand, like the Approvals
        // sidebar refresh — the icon spins while the list is loading.
        refresh() {
            this.fetch();
            if (this.isSalesRep) {
                this.fetchMyHoldings();
            } else {
                this.fetchMetrics();
                this.fetchUndepositedSummary();
                this.fetchCashOnDrawer();
            }
        },
        fetchMyHoldings() {
            axios.get('/remittances', { params: { option: 'my_holdings' } })
                .then(res => { this.myHoldings = res.data; })
                .catch(err => console.error(err));
        },
        fetchCashOnDrawer() {
            axios.get('/remittances', { params: { option: 'cash_on_drawer' } })
                .then(res => { this.cashOnDrawer = res.data; })
                .catch(err => console.error(err));
        },
        openDrawerModal() {
            this.showDrawerModal = true;
            this.fetchCashOnDrawer();
        },
        fetchMetrics() {
            axios.get('/remittances', {
                params: {
                    option: 'dashboard'
                }
            })
            .then(response => {
                if (response) {
                    this.metrics = response.data;
                }
            })
            .catch(err => console.log(err));
        },
        fetchUndepositedSummary() {
            axios.get('/remittances', {
                params: {
                    option: 'undeposited_summary',
                    location_id: this.filter.location_id === null || this.filter.location_id === '' ? null : Number(this.filter.location_id),
                }
            })
                .then(res => { this.undepositedSummary = res.data; })
                .catch(err => console.error(err));
        },
    }
};
</script>

<style scoped>
.deposit-status-chip {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 3px 10px; border-radius: 999px;
    font-size: 11px; font-weight: 700;
}
.deposit-status-chip.deposited { background: #dcfce7; color: #166534; }
.deposit-status-chip.pending   { background: #fef3c7; color: #92400e; }
.deposit-status-chip.banked    { background: #e0f2fe; color: #075985; }

.filter-segment {
    display: inline-flex;
    background: var(--brt-c-eaf2f0);
    border-radius: 10px;
    padding: 3px;
    gap: 2px;
    margin-bottom: 0.75rem;
}

.filter-segment-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: none;
    background: transparent;
    color: var(--brt-c-4a7a70);
    font-weight: 600;
    font-size: 0.8rem;
    padding: 0.38rem 0.85rem;
    border-radius: 8px;
    transition: all 0.18s ease;
    white-space: nowrap;
    cursor: pointer;
}

.filter-segment-btn i { font-size: 0.95rem; }

.filter-segment-btn:hover:not(.active) {
    background: rgba(var(--brt-primary-rgb), 0.1);
    color: var(--brt-primary);
}

.filter-segment-btn.active {
    background: var(--brt-primary);
    color: #fff;
    box-shadow: 0 2px 8px rgba(var(--brt-primary-rgb), 0.28);
}

.seg-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 16px;
    padding: 0 4px;
    border-radius: 8px;
    font-size: 10px;
    font-weight: 700;
    background: rgba(var(--brt-primary-rgb), 0.15);
    color: var(--brt-primary);
}

.filter-segment-btn.active .seg-count {
    background: rgba(255, 255, 255, 0.25);
    color: #fff;
}

/* The action buttons sit on the title row; the money figures drop to a band
   below, so the two no longer compete for the same cramped right edge. */
.header-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 0.5rem;
}

.remit-metrics {
    display: flex;
    flex-wrap: wrap;
    gap: 1rem;
}

/* Equal-width cards that fill the row and stack cleanly on narrow screens. */
.remit-metrics .cash-on-hand-card {
    flex: 1 1 260px;
    min-width: 0;
}

/* Spinning refresh icon, matching the Approvals sidebar refresh. */
.header-actions .create-btn .spin {
    animation: remit-refresh-spin 0.9s linear infinite;
}

@keyframes remit-refresh-spin {
    to { transform: rotate(360deg); }
}

/* Hamburger menu holding the remittance actions (Refresh stays outside it). */
.action-menu-wrap {
    position: relative;
}

.action-menu-toggle.open {
    background: var(--brt-c-f0f7f4, #f0f7f4);
}

.action-menu-backdrop {
    position: fixed;
    inset: 0;
    z-index: 1000;
}

.action-menu {
    position: absolute;
    right: 0;
    top: calc(100% + 6px);
    z-index: 1001;
    min-width: 220px;
    background: #fff;
    border: 1px solid var(--brt-border, #e6ede9);
    border-radius: 12px;
    box-shadow: 0 12px 28px rgba(15, 23, 42, 0.14);
    padding: 0.35rem;
    display: flex;
    flex-direction: column;
    gap: 0.1rem;
}

.action-menu-item {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    width: 100%;
    padding: 0.55rem 0.7rem;
    border: 0;
    background: transparent;
    border-radius: 8px;
    font-size: 0.86rem;
    color: var(--brt-ink, #16322e);
    text-align: left;
    cursor: pointer;
    transition: background 0.15s ease;
}

.action-menu-item:hover {
    background: var(--brt-c-f0f7f4, #f0f7f4);
}

.action-menu-item i {
    color: var(--brt-primary, #3d8d7a);
    font-size: 1rem;
    flex-shrink: 0;
}

.action-menu-item--primary {
    font-weight: 600;
    color: var(--brt-primary, #3d8d7a);
}

/* Cash in the Field / Pending Collections shown over the list as modals. The
   wrapped component brings its own card, so the dialog only sizes and scrolls. */
.remit-view-overlay {
    align-items: flex-start;
    overflow-y: auto;
    padding: 2rem 1rem;
}

.remit-view-dialog {
    width: min(100%, 1100px);
    margin: 0 auto;
}

.cash-on-hand-card {
    min-width: 220px;
    padding: 0.75rem 1rem;
    border-radius: 14px;
    background: linear-gradient(135deg, var(--brt-c-f4fbf8) 0%, var(--brt-c-e7f6ef) 100%);
    border: 1px solid rgba(var(--brt-c-16423c-rgb), 0.12);
    box-shadow: 0 8px 18px rgba(var(--brt-c-16423c-rgb), 0.08);
    text-align: left;
}

.undeposited-card {
    cursor: pointer;
    background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
    border-color: rgba(146, 64, 14, 0.15);
    transition: box-shadow 0.15s;
}
.undeposited-card:hover { box-shadow: 0 10px 22px rgba(146, 64, 14, 0.15); }
.undeposited-card .cash-on-hand-label { color: #92400e; }

.cash-on-hand-label {
    display: block;
    font-size: 0.75rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--brt-c-5f7f77);
}

.cash-on-hand-value {
    display: block;
    margin-top: 0.3rem;
    font-size: 1.2rem;
    font-weight: 700;
    color: var(--brt-c-16423c);
    line-height: 1.3;
}

.cash-on-hand-sub {
    display: block;
    margin-top: 0.15rem;
    font-size: 0.72rem;
    color: var(--brt-c-5f7f77);
}

/* Cash on Drawer — the admin's Total Cash on Hand card opens a per-rep modal */
.cash-drawer-card {
    cursor: pointer;
    transition: box-shadow 0.15s ease;
}

.cash-drawer-card:hover {
    box-shadow: 0 10px 22px rgba(var(--brt-c-16423c-rgb), 0.16);
}

.cash-drawer-card .cash-on-hand-sub i {
    margin-right: 0.2rem;
}

.drawer-modal-kicker {
    display: block;
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: var(--brt-c-5f7f77);
}

.cash-drawer-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    padding: 0.5rem 0;
    font-size: 0.86rem;
    border-bottom: 1px solid rgba(var(--brt-c-16423c-rgb), 0.08);
}

.cash-drawer-row.muted .cash-drawer-rep,
.cash-drawer-row.muted .cash-drawer-amt {
    color: var(--brt-c-5f7f77);
    font-style: italic;
}

.cash-drawer-rep {
    color: var(--brt-c-16423c);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.cash-drawer-amt {
    font-weight: 700;
    color: var(--brt-c-16423c);
    white-space: nowrap;
    flex-shrink: 0;
}

.cash-drawer-count {
    margin-left: 0.3rem;
    font-weight: 600;
    color: var(--brt-c-5f7f77);
}

.cash-drawer-count::before { content: "("; }
.cash-drawer-count::after { content: ")"; }

.cash-drawer-empty {
    font-size: 0.85rem;
    color: var(--brt-c-5f7f77);
    text-align: center;
    padding: 1.25rem 0;
}

.cash-drawer-total {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    margin-top: 0.5rem;
    padding-top: 0.6rem;
    border-top: 2px solid rgba(var(--brt-c-16423c-rgb), 0.18);
    font-weight: 800;
    font-size: 0.9rem;
    color: var(--brt-c-16423c);
}
</style>
