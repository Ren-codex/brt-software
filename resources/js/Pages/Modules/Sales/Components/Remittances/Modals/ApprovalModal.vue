<template>
    <div class="remit-approval-root">
    <div
        v-show="showModal"
        class="modal-overlay"
        :class="{ active: showModal }"
        @click.self="hide"
    >
        <div class="modal-container modal-lg">
            <div class="modal-header">
                <div class="d-flex align-items-center gap-2">
                    <div class="modal-header-icon">
                        <i class="ri-checkbox-circle-line"></i>
                    </div>
                    <div>
                        <h5 class="modal-title mb-0">Remittance Verification</h5>
                        <p class="modal-subtitle mb-0" v-if="item">
                            {{ item.remittance_no }} &middot; {{ formatCurrency(item.total_amount) }}
                        </p>
                    </div>
                </div>
                <button class="close-btn" @click="hide">
                    <i class="ri-close-line"></i>
                </button>
            </div>

            <div class="modal-body">
                <div class="success-alert" v-if="saveSuccess">
                    <i class="ri-checkbox-circle-fill"></i>
                    <span>Verification has been saved successfully!</span>
                </div>

                <form @submit.prevent="submit">
                    <!-- Approve / Disapprove toggle -->
                    <div class="mb-3">
                        <div class="d-flex gap-3" style="font-size:14px">
                            <label class="d-flex align-items-center gap-1">
                                <input type="radio" v-model="form.status" value="Approve"> Verify
                            </label>
                            <label class="d-flex align-items-center gap-1">
                                <input type="radio" v-model="form.status" value="Disapprove"> Disapprove
                            </label>
                        </div>
                        <span class="error-message" v-if="form.errors.status">{{ form.errors.status }}</span>
                    </div>

                    <!-- Cash verification — only shown when approving -->
                    <template v-if="form.status === 'Approve'">
                        <div class="summary-panel mb-3" v-if="item">
                            <div>
                                <div class="summary-label">Remittance Total</div>
                                <div class="summary-value">{{ formatCurrency(item.total_amount) }}</div>
                            </div>
                            <div class="text-end">
                                <div class="summary-label">Submitted by</div>
                                <div class="summary-rep">{{ item.created_by?.fullname || '-' }}</div>
                            </div>
                        </div>

                        <!-- What the rep physically hands over: cash to count and
                             cheques to receive. A transfer is already in the bank,
                             so it is noted apart, never mixed into the cash. -->
                        <div class="remit-handover mb-3" v-if="cashToRemit > 0 || chequeToRemit > 0">
                            <div class="remit-stat cash" v-if="cashToRemit > 0">
                                <div class="remit-stat-label"><i class="ri-money-dollar-circle-line"></i> Cash to remit</div>
                                <div class="remit-stat-value">{{ formatCurrency(cashToRemit) }}</div>
                            </div>
                            <div class="remit-stat cheque" v-if="chequeToRemit > 0">
                                <div class="remit-stat-label"><i class="ri-file-list-3-line"></i> Cheques<span v-if="chequeCount"> ({{ chequeCount }})</span></div>
                                <div class="remit-stat-value">{{ formatCurrency(chequeToRemit) }}</div>
                            </div>
                        </div>
                        <p class="remit-transfer-note" v-if="transferTotal > 0">
                            <i class="ri-bank-line"></i>
                            {{ formatCurrency(transferTotal) }} by bank transfer is already in the bank — just confirm it below, no cash to count.
                        </p>

                        <div class="mb-2">
                            <label class="form-label">Amount Received <span class="text-danger">*</span></label>
                            <div class="table-responsive">
                                <table class="table table-sm received-table mb-0">
                                    <thead>
                                        <tr>
                                            <th>Payment</th>
                                            <th class="text-end">Amount</th>
                                            <th class="text-end">Amount Received</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="row in paymentBreakdown" :key="row.mode">
                                            <td>
                                                {{ row.mode }}
                                                <div v-if="row.banks && row.banks.length" class="mode-bank">
                                                    <i class="ri-bank-line"></i> {{ row.banks.join(', ') }}
                                                </div>
                                            </td>
                                            <td class="text-end">{{ row.amount !== null ? formatCurrency(row.amount) : '—' }}</td>
                                            <td class="text-end">
                                                <!-- A transfer is already in the bank, so it is confirmed,
                                                     not counted. Cash and cheques are still keyed in. -->
                                                <template v-if="isElectronic(row.mode)">
                                                    <button
                                                        v-if="!isConfirmed(row)"
                                                        type="button"
                                                        class="confirm-received-btn"
                                                        @click="confirmReceived(row)"
                                                    >
                                                        <i class="ri-checkbox-circle-line"></i> Confirm in bank
                                                    </button>
                                                    <span v-else class="received-confirmed">
                                                        <i class="ri-checkbox-circle-fill"></i> In the bank
                                                        <button type="button" class="undo-confirm" @click="undoConfirm(row)">undo</button>
                                                    </span>
                                                </template>
                                                <AmountInput
                                                    v-else
                                                    class="form-control form-control-sm text-end ms-auto"
                                                    v-model="form.received_breakdown[row.mode]"
                                                />
                                            </td>
                                        </tr>
                                        <!-- Each cheque is received on its own line: its
                                             amount is fixed on the cheque, so it is confirmed,
                                             not keyed in. -->
                                        <tr v-for="c in chequeReceipts" :key="'chq-' + c.id">
                                            <td>
                                                Cheque <span class="font-monospace">{{ c.number || '—' }}</span>
                                                <div v-if="c.bank" class="mode-bank">
                                                    <i class="ri-bank-line"></i> {{ c.bank }}
                                                </div>
                                            </td>
                                            <td class="text-end">{{ formatCurrency(c.amount) }}</td>
                                            <td class="text-end">
                                                <button
                                                    v-if="!isChequeConfirmed(c)"
                                                    type="button"
                                                    class="confirm-received-btn"
                                                    @click="confirmCheque(c)"
                                                >
                                                    <i class="ri-checkbox-circle-line"></i> Received
                                                </button>
                                                <span v-else class="received-confirmed">
                                                    <i class="ri-checkbox-circle-fill"></i> Received
                                                    <button type="button" class="undo-confirm" @click="undoCheque(c)">undo</button>
                                                </span>
                                            </td>
                                        </tr>
                                        <tr v-if="paymentBreakdown.length === 0 && chequeReceipts.length === 0">
                                            <td colspan="3" class="text-center text-muted">No receipts found.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <span class="error-message" v-if="form.errors.received_amount">{{ form.errors.received_amount }}</span>

                            <div class="retag-entry" v-if="canCorrectMode">
                                <button type="button" class="retag-link" @click="openRetag">
                                    <i class="ri-edit-2-line"></i> Wrong payment mode? Fix a receipt
                                </button>
                            </div>
                        </div>

                        <!-- Variance display -->
                        <div class="variance-line mb-3" v-if="hasReceivedInput">
                            <span class="variance-label">Variance:</span>
                            <span :class="['variance-badge', variance === 0 ? 'ok' : 'warn']">
                                <template v-if="variance === 0">
                                    ₱0.00 &mdash; Amounts match ✓
                                </template>
                                <template v-else>
                                    {{ variance > 0 ? '+' : '' }}{{ formatCurrency(variance) }} &mdash; Discrepancy
                                </template>
                            </span>
                        </div>

                        <!-- Received via — derived from which payment modes were entered above, not picked separately -->
                        <div class="mb-3" v-if="receivedViaModes.length">
                            <label class="form-label">Received Via</label>
                            <div>
                                <span v-for="mode in receivedViaModes" :key="mode" class="received-via-chip">{{ mode }}</span>
                            </div>
                            <span class="error-message" v-if="form.errors.received_via">{{ form.errors.received_via }}</span>
                        </div>

                    </template>

                    <!-- Remarks / discrepancy reason. When there's a variance, this becomes
                         the required explanation that gets carried into the journal entry. -->
                    <div class="mb-3">
                        <label class="form-label">
                            {{ form.status === 'Approve' && variance !== 0 ? 'Reason for Discrepancy' : 'Remarks' }}
                            <span v-if="form.status === 'Approve' && variance !== 0" class="text-danger">*</span>
                        </label>
                        <textarea
                            class="form-control"
                            :placeholder="remarksPlaceholder"
                            rows="4"
                            v-model="form.remarks"
                            :class="{ 'input-error': form.errors.remarks }"
                        ></textarea>
                        <div class="variance-hint" v-if="form.status === 'Approve' && variance !== 0">
                            Discrepancy of {{ formatCurrency(Math.abs(variance)) }} ({{ variance > 0 ? 'overage' : 'shortage' }}) — please explain. This reason is recorded on the journal entry.
                        </div>
                        <span class="error-message" v-if="form.errors.remarks">{{ form.errors.remarks }}</span>
                    </div>

                    <div class="form-actions">
                        <button type="button" class="btn btn-cancel" @click="hide">
                            <i class="ri-close-line"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-save" :disabled="form.processing || !form.status">
                            <i class="ri-save-line" v-if="!form.processing"></i>
                            <i class="ri-loader-4-line spinner" v-else></i>
                            {{ form.processing ? 'Saving...' : 'Submit' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

        <!-- Fix a receipt's payment mode while this remittance is still being
             verified: voids + re-records it, keeping it on the remittance. -->
        <div v-if="retag.show" class="modal-overlay active retag-overlay" @click.self="closeRetag">
            <div class="modal-container modal-md">
                <div class="modal-header">
                    <div class="d-flex align-items-center gap-2">
                        <div class="modal-header-icon"><i class="ri-edit-2-line"></i></div>
                        <div>
                            <h5 class="modal-title mb-0">Correct a receipt's mode</h5>
                            <p class="modal-subtitle mb-0">Voids the receipt and re-records it with the right mode, keeping it on this remittance</p>
                        </div>
                    </div>
                    <button class="close-btn" @click="closeRetag"><i class="ri-close-line"></i></button>
                </div>
                <div class="modal-body">
                    <div v-for="r in retagReceipts" :key="r.id" class="retag-row">
                        <div class="retag-row-head">
                            <div class="retag-row-info">
                                <strong>{{ r.receipt_number || 'Receipt' }}</strong>
                                <span class="retag-meta">{{ r.customer?.name || '—' }} · {{ formatCurrency(r.amount_paid) }} · {{ r.payment_mode || '—' }}</span>
                            </div>
                            <button type="button" class="retag-btn" v-if="retag.receiptId !== r.id" @click="pickRetag(r)">
                                <i class="ri-edit-2-line"></i> Re-tag
                            </button>
                        </div>

                        <div v-if="retag.receiptId === r.id" class="retag-form">
                            <label class="form-label">New mode</label>
                            <select class="form-control form-control-sm" v-model="retag.newMode">
                                <option value="" disabled>Choose the correct mode…</option>
                                <option value="Cash">Cash</option>
                                <option value="Bank Transfer">Bank Transfer</option>
                                <option value="Check">Cheque</option>
                            </select>

                            <template v-if="retag.newMode === 'Bank Transfer' || retag.newMode === 'Check'">
                                <label class="form-label mt-2">Bank</label>
                                <select class="form-control form-control-sm" v-model="retag.bankAccountId">
                                    <option :value="null" disabled>Choose the bank…</option>
                                    <option v-for="b in bankAccounts" :key="b.id" :value="b.id">
                                        {{ b.bank_name }}<template v-if="b.account_name"> — {{ b.account_name }}</template>
                                    </option>
                                </select>
                            </template>

                            <template v-if="retag.newMode === 'Check'">
                                <label class="form-label mt-2">Cheque number</label>
                                <input type="text" class="form-control form-control-sm" v-model="retag.referenceNumber" placeholder="e.g. 00123">
                                <label class="form-label mt-2">Cheque date</label>
                                <input type="date" class="form-control form-control-sm" v-model="retag.checkDate">
                            </template>

                            <label class="form-label mt-2">Reason</label>
                            <textarea class="form-control form-control-sm" rows="2" v-model="retag.reason" placeholder="why the mode is being changed"></textarea>

                            <div v-if="retag.error" class="text-danger small mt-1">{{ retag.error }}</div>
                            <div class="retag-note mt-2">
                                <i class="ri-information-line"></i>
                                <span>The receipt gets a new OR number; the old one stays voided, for the record.</span>
                            </div>
                            <div class="retag-actions mt-2">
                                <button type="button" class="btn btn-sm btn-cancel" @click="retag.receiptId = null">Cancel</button>
                                <button type="button" class="btn btn-sm btn-save" :disabled="retag.saving" @click="submitRetag(r)">
                                    <i class="ri-loader-4-line spinner" v-if="retag.saving"></i>
                                    {{ retag.saving ? 'Saving…' : 'Void & Re-record' }}
                                </button>
                            </div>
                        </div>
                    </div>
                    <p v-if="retagReceipts.length === 0" class="text-muted small text-center mb-0">No receipts to re-tag.</p>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
import { useForm } from '@inertiajs/vue3';
import AmountInput from '@/Shared/Components/Forms/AmountInput.vue';

export default {
    components: { AmountInput },
    props: ['item'],
    data() {
        return {
            form: useForm({
                status: 'Approve',
                received_amount: null,
                received_breakdown: {},
                received_via: null,
                reference_no: null,
                remarks: null,
            }),
            showModal: false,
            saveSuccess: false,
            // Which individual cheques the verifier has confirmed receiving.
            confirmedCheques: {},
            // Fresh remittance copy after a mode correction (see activeItem).
            localItem: null,
            bankAccounts: [],
            retag: {
                show: false,
                receiptId: null,
                newMode: '',
                bankAccountId: null,
                referenceNumber: '',
                checkDate: '',
                reason: '',
                saving: false,
                error: '',
            },
        };
    },
    computed: {
        // The remittance we show: the live prop normally, but the fresh copy a
        // mode correction returns once one has been made — so the table updates
        // without leaning on the parent's reload (some parents use it to close
        // this modal).
        activeItem() {
            return this.localItem || this.item;
        },
        // Re-moding voids + re-records a receipt, so it asks for the same
        // approver grant as voiding one; a rep cannot re-mode their own.
        canCorrectMode() {
            const sales = this.$page.props.permissions?.sales ?? {};
            const receipts = sales.receipts ?? [];
            const moduleAdmin = (sales._module ?? []).includes('admin');
            return receipts.includes('approver') || moduleAdmin;
        },
        retagReceipts() {
            return (this.activeItem && Array.isArray(this.activeItem.receipts)) ? this.activeItem.receipts : [];
        },
        // Amount received is captured per payment mode present on the
        // remittance's receipts, since a single remittance can bundle cash,
        // check, and bank transfer receipts together.
        paymentBreakdown() {
            if (!this.activeItem || !Array.isArray(this.activeItem.receipts)) return [];
            const order = ['Cash', 'Bank Transfer'];
            const totals = {};
            const banks = {};
            this.activeItem.receipts.forEach(r => {
                const mode = r.payment_mode || 'Cash';
                // Cheques are verified one by one below, each with its own number,
                // bank and amount — never summed into a single "Check" line.
                if (String(mode).trim().toLowerCase() === 'check') return;
                totals[mode] = (totals[mode] || 0) + (parseFloat(r.amount_paid) || 0);
                // Where the money landed, for the modes that name a bank.
                if (r.bank_account) {
                    (banks[mode] = banks[mode] || new Set()).add(r.bank_account);
                }
            });
            return Object.keys(totals)
                .sort((a, b) => {
                    const ai = order.indexOf(a);
                    const bi = order.indexOf(b);
                    if (ai === -1 && bi === -1) return a.localeCompare(b);
                    if (ai === -1) return 1;
                    if (bi === -1) return -1;
                    return ai - bi;
                })
                .map(mode => ({ mode, amount: totals[mode], banks: banks[mode] ? Array.from(banks[mode]) : [] }));
        },
        // Physical cash the rep counts out of the drawer.
        cashToRemit() {
            return this.paymentBreakdown
                .filter(r => r.mode.trim().toLowerCase() === 'cash')
                .reduce((sum, r) => sum + (r.amount || 0), 0);
        },
        // Each cheque on its own, with its number, bank and amount, so the
        // verifier confirms them one by one instead of as a combined total.
        chequeReceipts() {
            if (!this.activeItem || !Array.isArray(this.activeItem.receipts)) return [];
            return this.activeItem.receipts
                .filter(r => String(r.payment_mode || '').trim().toLowerCase() === 'check')
                .map(r => ({
                    id: r.id,
                    number: r.reference_number,
                    bank: r.bank_account,
                    amount: parseFloat(r.amount_paid) || 0,
                    date: r.receipt_date,
                }));
        },
        // Cheques handed over as paper — their own pile, never counted as cash.
        chequeToRemit() {
            return this.chequeReceipts.reduce((sum, c) => sum + (c.amount || 0), 0);
        },
        chequeCount() {
            return this.chequeReceipts.length;
        },
        // Already in the bank — noted apart from the physical handover.
        transferTotal() {
            return this.paymentBreakdown
                .filter(r => this.isElectronic(r.mode))
                .reduce((sum, r) => sum + (r.amount || 0), 0);
        },
        hasReceivedInput() {
            return Object.values(this.form.received_breakdown || {})
                .some(v => v !== null && v !== '' && v !== undefined);
        },
        totalReceived() {
            return Object.values(this.form.received_breakdown || {})
                .reduce((sum, v) => sum + (parseFloat(v) || 0), 0);
        },
        // "Received Via" is no longer picked separately — it's whichever
        // payment modes the verifier actually entered an amount for above.
        receivedViaModes() {
            return Object.entries(this.form.received_breakdown || {})
                .filter(([, v]) => v !== null && v !== '' && v !== undefined)
                .map(([mode]) => mode);
        },
        hasCheckMode() {
            return this.receivedViaModes.some(m => m.toLowerCase() === 'check');
        },
        variance() {
            if (!this.hasReceivedInput) return 0;
            if (!this.activeItem) return 0;
            return Math.round(((this.totalReceived - parseFloat(this.activeItem.total_amount)) + Number.EPSILON) * 100) / 100;
        },
        remarksPlaceholder() {
            if (this.form.status === 'Approve' && this.variance !== 0) {
                return 'Required — explain the variance...';
            }
            return 'Optional notes...';
        },
    },
    methods: {
        show() {
            this.localItem = null;
            this.form.reset();
            this.confirmedCheques = {};
            this.resetBreakdown();
            this.showModal = true;
        },
        resetBreakdown() {
            const breakdown = {};
            this.paymentBreakdown.forEach(row => {
                breakdown[row.mode] = null;
            });
            this.form.received_breakdown = breakdown;
        },
        openRetag() {
            this.retag.show = true;
            this.retag.receiptId = null;
            if (!this.bankAccounts.length) this.fetchBankAccounts();
        },
        closeRetag() {
            this.retag.show = false;
            this.retag.receiptId = null;
        },
        pickRetag(receipt) {
            this.retag.receiptId = receipt.id;
            this.retag.newMode = '';
            this.retag.bankAccountId = null;
            this.retag.referenceNumber = '';
            this.retag.checkDate = '';
            this.retag.reason = '';
            this.retag.error = '';
        },
        fetchBankAccounts() {
            axios.get('/bank-accounts/payment-options')
                .then(res => { this.bankAccounts = res.data || []; })
                .catch(() => { this.bankAccounts = []; });
        },
        submitRetag(receipt) {
            const t = this.retag;
            const needsBank = t.newMode === 'Bank Transfer' || t.newMode === 'Check';
            if (!t.newMode) { t.error = 'Choose the new mode.'; return; }
            if (needsBank && !t.bankAccountId) { t.error = 'Choose the bank.'; return; }
            if (t.newMode === 'Check' && !t.referenceNumber.trim()) { t.error = 'Enter the cheque number.'; return; }
            if (t.newMode === 'Check' && !t.checkDate) { t.error = 'Enter the cheque date.'; return; }
            if (!t.reason.trim()) { t.error = 'Say why — it stays on the record.'; return; }
            t.saving = true; t.error = '';
            axios.put(`/remittances/${this.activeItem.id}/receipts/${receipt.id}/correct-mode`, {
                payment_mode: t.newMode,
                bank_account_id: needsBank ? t.bankAccountId : null,
                reference_number: t.newMode === 'Check' ? t.referenceNumber.trim() : null,
                check_date: t.newMode === 'Check' ? t.checkDate : null,
                reason: t.reason.trim(),
            })
            .then(res => {
                t.saving = false;
                // Refresh from the returned remittance so the table re-tallies by
                // mode, and start the verifier's counts over since receipts moved.
                this.localItem = res.data?.data || this.localItem;
                this.confirmedCheques = {};
                this.resetBreakdown();
                this.retag.receiptId = null;
                this.retag.show = false;
            })
            .catch(err => {
                t.saving = false;
                const e = err.response?.data?.errors || {};
                t.error = e.payment_mode?.[0] || e.reference_number?.[0] || e.bank_account_id?.[0]
                    || err.response?.data?.message || err.response?.data?.info
                    || 'Could not correct the mode.';
            });
        },
        isChequeConfirmed(cheque) {
            return !!this.confirmedCheques[cheque.id];
        },
        confirmCheque(cheque) {
            this.confirmedCheques = { ...this.confirmedCheques, [cheque.id]: true };
            this.syncChequeTotal();
        },
        undoCheque(cheque) {
            const next = { ...this.confirmedCheques };
            delete next[cheque.id];
            this.confirmedCheques = next;
            this.syncChequeTotal();
        },
        // Cheques are confirmed one at a time, but the backend posts the batch as
        // a single "Check" amount, so keep that total in step with what's ticked.
        syncChequeTotal() {
            const total = this.chequeReceipts
                .filter(c => this.confirmedCheques[c.id])
                .reduce((sum, c) => sum + (c.amount || 0), 0);
            this.form.received_breakdown = {
                ...this.form.received_breakdown,
                Check: total > 0 ? Math.round(total * 100) / 100 : null,
            };
        },
        // A transfer is money already sitting in an account, so it is
        // confirmed rather than counted; cash and cheques are keyed in by hand.
        isElectronic(mode) {
            return ['bank transfer'].includes(String(mode || '').trim().toLowerCase());
        },
        isConfirmed(row) {
            const v = this.form.received_breakdown[row.mode];
            return v !== null && v !== '' && v !== undefined;
        },
        confirmReceived(row) {
            // Confirming says the full amount landed; a short transfer is the
            // bank's problem to chase, not something verified here.
            this.form.received_breakdown[row.mode] = row.amount;
        },
        undoConfirm(row) {
            this.form.received_breakdown[row.mode] = null;
        },
        submit() {
            if (this.form.status === 'Approve' && !this.hasReceivedInput) {
                this.form.setError('received_amount', 'Enter the amount received for at least one payment method.');
                return;
            }
            if (this.form.status === 'Approve' && this.variance !== 0 && !this.form.remarks?.trim()) {
                this.form.setError('remarks', 'Remarks are required when there is a variance.');
                return;
            }
            this.form.received_amount = this.totalReceived;
            this.form.received_via = this.receivedViaModes.join(', ');
            // Each cheque's number already lives on its receipt; carry the
            // confirmed ones onto the remittance as its reference, no retyping.
            this.form.reference_no = this.chequeReceipts
                .filter(c => this.confirmedCheques[c.id])
                .map(c => c.number)
                .filter(Boolean)
                .join(', ') || null;
            // Absolute path: the relative form resolved against the current URL
            // and broke on any route deeper than /remittances.
            const wasApproved = this.form.status === 'Approve';
            this.form.post(`/remittances/${this.item.id}/approve`, {
                onSuccess: () => {
                    if (wasApproved) {
                        this.$emit('reload');
                        this.hide();
                        this.$approved('Remittance ' + (this.item.remittance_no || '#' + this.item.id));
                        return;
                    }
                    this.saveSuccess = true;
                    setTimeout(() => {
                        this.$emit('reload');
                        this.hide();
                    }, 1500);
                },
            });
        },
        hide() {
            this.saveSuccess = false;
            this.showModal = false;
            this.$emit('hide');
            this.form.reset();
            this.form.clearErrors();
        },
        formatCurrency(value) {
            if (!value && value !== 0) return '-';
            return '₱' + Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },
    },
};
</script>

<style scoped>
.modal-overlay { z-index: 50; }
.modal-container { overflow: hidden; width: 100%; padding: 0; }
.modal-body { padding: 1.2rem 1.4rem; }
.modal-title { font-size: 0.95rem; font-weight: 700; color: var(--brt-ink); }
.modal-subtitle { font-size: 0.76rem; color: var(--brt-muted); }
.form-actions .btn { min-width: 120px; }

.summary-panel {
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: var(--brt-c-f4fbf8);
    border: 1px solid var(--brt-border);
    border-radius: 10px;
    padding: 0.7rem 1rem;
}
.summary-label {
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--brt-muted);
    text-transform: uppercase;
    letter-spacing: 0.05em;
}
.summary-value {
    font-size: 1rem;
    font-weight: 700;
    color: var(--brt-c-16423c);
}
.summary-rep {
    font-size: 0.85rem;
    font-weight: 600;
    color: var(--brt-c-16422c);
}

.remit-handover {
    display: flex;
    gap: 0.75rem;
}
.remit-stat {
    flex: 1;
    border-radius: 10px;
    padding: 0.7rem 0.9rem;
    border: 1px solid transparent;
}
.remit-stat.cash   { background: #ecfdf3; border-color: #86efac; box-shadow: 0 1px 3px rgba(21, 128, 61, 0.1); }
.remit-stat.cheque { background: #fff7ed; border-color: #fdba74; box-shadow: 0 1px 3px rgba(194, 65, 12, 0.08); }
.remit-stat-label {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--brt-muted);
}
.remit-stat.cash .remit-stat-label   { color: #15803d; }
.remit-stat.cheque .remit-stat-label { color: #c2410c; }
/* The amount actually handed over is the number the verifier acts on, so it is
   emphasized — larger and in its accent colour — to keep it from being read as
   the (neutral, smaller) Remittance Total above. */
.remit-stat-value {
    margin-top: 2px;
    font-size: 1.7rem;
    font-weight: 800;
    line-height: 1.1;
    letter-spacing: -0.01em;
    color: var(--brt-ink);
}
.remit-stat.cash .remit-stat-value   { color: #15803d; }
.remit-stat.cheque .remit-stat-value { color: #c2410c; }
.remit-transfer-note {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: -0.4rem 0 0.9rem;
    font-size: 0.78rem;
    color: var(--brt-muted);
}
.remit-transfer-note i { color: #0369a1; }

.received-table { font-size: 0.85rem; }
.received-table th { color: var(--brt-muted); font-weight: 600; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.03em; border-top: none; }
.received-table td { vertical-align: middle; }
.received-table input { width: 120px; }
.mode-bank {
    font-size: 0.72rem;
    color: var(--brt-muted);
    margin-top: 2px;
}
.mode-bank i { font-size: 0.8rem; }

.confirm-received-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 12px;
    border: 1px solid var(--brt-primary);
    background: rgba(var(--brt-primary-rgb), 0.08);
    color: var(--brt-primary);
    border-radius: 8px;
    font-size: 0.78rem;
    font-weight: 600;
}
.confirm-received-btn:hover { background: rgba(var(--brt-primary-rgb), 0.16); }

.received-confirmed {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: #166534;
    font-size: 0.8rem;
    font-weight: 600;
}
.received-confirmed i { font-size: 1rem; }
.undo-confirm {
    border: none;
    background: transparent;
    color: var(--brt-muted);
    font-size: 0.72rem;
    font-weight: 500;
    text-decoration: underline;
    padding: 0;
}

.received-via-chip {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    margin-right: 6px;
    border-radius: 20px;
    background: rgba(var(--brt-primary-rgb),0.12);
    color: var(--brt-ink);
    font-weight: 600;
    font-size: 0.78rem;
}

.variance-line {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.82rem;
}
.variance-label { color: var(--brt-muted); }
.variance-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 10px;
    border-radius: 20px;
    font-weight: 700;
    font-size: 0.8rem;
}
.variance-badge.ok { background: #e8f5e9; color: #2e7d32; }
.variance-badge.warn { background: #ffebee; color: #c62828; }

.variance-hint {
    font-size: 0.75rem;
    color: #c62828;
    margin-top: 4px;
}

/* ── Correct-a-receipt's-mode: entry link + stacked sub-modal ── */
.retag-entry {
    margin-top: 0.5rem;
}

.retag-link {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    background: transparent;
    border: 0;
    padding: 0;
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--brt-primary, #3d8d7a);
    cursor: pointer;
}

.retag-link:hover { text-decoration: underline; }

/* Sits above the verification modal (z-index 1060). */
.retag-overlay { z-index: 1200 !important; }

.retag-row {
    border: 1px solid var(--brt-c-cfe5dc, #e6ede9);
    border-radius: 10px;
    padding: 0.6rem 0.75rem;
    margin-bottom: 0.6rem;
}

.retag-row-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
}

.retag-row-info { display: flex; flex-direction: column; min-width: 0; }

.retag-meta {
    font-size: 0.76rem;
    color: var(--brt-muted, #6b8c85);
}

.retag-btn {
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    border: 1px solid var(--brt-c-cfe5dc, #cfe5dc);
    background: #fff;
    color: var(--brt-primary, #3d8d7a);
    border-radius: 7px;
    padding: 0.25rem 0.55rem;
    font-size: 0.76rem;
    font-weight: 600;
    cursor: pointer;
}

.retag-btn:hover { background: var(--brt-c-eef8f4, #eef8f4); }

.retag-form {
    margin-top: 0.6rem;
    padding-top: 0.6rem;
    border-top: 1px dashed var(--brt-c-cfe5dc, #e6ede9);
}

.retag-form .form-label {
    display: block;
    font-size: 0.76rem;
    font-weight: 600;
    color: var(--brt-ink, #16322e);
    margin-bottom: 0.2rem;
}

.retag-note {
    display: flex;
    align-items: flex-start;
    gap: 0.4rem;
    font-size: 0.74rem;
    color: #92400e;
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-radius: 8px;
    padding: 0.45rem 0.6rem;
}

.retag-note i { color: #b45309; margin-top: 1px; flex-shrink: 0; }

.retag-actions {
    display: flex;
    justify-content: flex-end;
    gap: 0.5rem;
}
</style>
