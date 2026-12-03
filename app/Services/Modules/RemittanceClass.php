<?php

namespace App\Services\Modules;


use App\Models\Remittance;
use App\Models\Receipt;
use App\Models\SalesOrder;
use App\Models\ArInvoice;
use App\Models\Employee;
use App\Models\ListStatus;
use App\Http\Resources\Libraries\RemittanceResource;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use App\Services\SeriesService;
use App\Services\Accounting\JournalEntryService;
use Illuminate\Validation\ValidationException;
use App\Services\System\Permission\PermissionService;

class RemittanceClass
{
    protected $series_service;
    protected $journalEntryService;

    public function __construct(
        SeriesService $series_service,
        JournalEntryService $journalEntryService,
    ) {
        $this->series_service = $series_service;
        $this->journalEntryService = $journalEntryService;
    }

    /**
     * Statuses are resolved by slug rather than hardcoded ids, matching
     * ArInvoiceClass. The previous hardcoded ids pointed at the wrong rows.
     */
    private function statusId(string $slug): int
    {
        $status = ListStatus::getBySlug($slug);

        if (! $status) {
            throw ValidationException::withMessages([
                'status' => "The '{$slug}' status is missing from list_statuses.",
            ]);
        }

        return $status->id;
    }

    public function lists($request)
    {
        $user = Auth::user();
        // null = a sales administrator, unrestricted. Any other value filters,
        // and -1 matches nothing: a user with no employee record sees no one's
        // sales rather than everyone's. See PermissionService::salesScopeEmployeeId.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId($user);

        $query = Remittance::with(['receipts.arInvoice.sales_order', 'receipts.customer', 'receipts.status', 'receipts.bankAccount', 'status', 'createdBy.employee', 'approvedBy.employee', 'bankDeposit.bankAccount'])
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('receipts.arInvoice.sales_order', function ($soQuery) use ($employeeId) {
                    $soQuery->where(function ($salesOrderQuery) use ($employeeId) {
                        $salesOrderQuery
                            ->where('added_by_id', Auth::id() ?? -1)
                            ->orWhere('sales_rep_id', $employeeId);
                    });
                });
            })
            ->when($request->location_id, function ($query, $locationId) {
                $query->whereHas('receipts', function ($q) use ($locationId) {
                    $q->where(function ($inner) use ($locationId) {
                        $inner->whereHas('arInvoice.sales_order', function ($soQ) use ($locationId) {
                            $soQ->where('location_id', $locationId)
                                ->orWhereNull('location_id');
                        })->orWhereDoesntHave('arInvoice');
                    });
                });
            })
            ->when($request->keyword, function ($query, $keyword) {
                $query->where('remittance_no', 'LIKE', "%{$keyword}%");
            })
            ->when($request->status === 'undeposited', function ($query) {
                $query->whereHas('status', fn ($q) => $q->where('slug', 'liquidated'))
                    ->whereNull('bank_deposit_id');
            })
            ->when($request->status && $request->status !== 'undeposited', function ($query) use ($request) {
                $query->whereHas('status', function ($q) use ($request) {
                    $q->where('slug', $request->status);
                });
            });

        return RemittanceResource::collection(
            $query->orderBy('created_at', 'DESC')
                  ->sortFromRequest()
                  ->paginate($request->count ?: 10)
        );
    }

    /**
     * Pending collections this employee is answerable for.
     *
     * Whoever is holding the money answers for it: a driver's COD cash is the
     * driver's until they hand it over, not the rep's because their name is on
     * the order. Receipts recorded before custody was tracked have no holder,
     * so they stay with the order's rep rather than being stranded.
     */
    private function heldByScope($query, int $employeeId)
    {
        return $query->whereNull('remittance_id')
            ->whereHas('status', fn ($q) => $q->where('slug', 'pending'))
            ->where(function ($q) {
                $q->whereNull('receipt_type')->orWhere('receipt_type', '!=', 'refund');
            })
            // Two conditions, both required.
            //
            // In my hands: you cannot remit cash a driver is still carrying,
            // whoever's sale it is. A null holder is an old record from before
            // custody was tracked — nobody knows where it is, and refusing it
            // would strand it with no way to ever clear it.
            ->where(function ($q) use ($employeeId) {
                $q->where('held_by_employee_id', $employeeId)
                    ->orWhereNull('held_by_employee_id');
            })
            // And my sale: the rep on the order answers for it the whole way
            // through to the remittance. Whoever typed the order in does not
            // come into it — except on a walk-in booked with no rep at all,
            // which would otherwise belong to nobody and could never clear.
            ->whereHas('arInvoice.sales_order', function ($so) use ($employeeId) {
                $so->where('sales_rep_id', $employeeId)
                    ->orWhere(function ($unrepped) {
                        $unrepped->whereNull('sales_rep_id')
                            ->where('added_by_id', Auth::id() ?? -1);
                    });
            });
    }

    /**
     * Money collected but not yet turned in, by the person carrying it.
     *
     * A city run clears the same afternoon, so anything with days on it is
     * worth a phone call — and an out-of-town order legitimately takes longer,
     * which is why each row says whether it is one.
     */
    public function fieldCollections($request)
    {
        // null = a sales administrator, unrestricted. Any other value filters,
        // and -1 matches nothing: a user with no employee record sees no one's
        // sales rather than everyone's. See PermissionService::salesScopeEmployeeId.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId(Auth::user());

        return Receipt::with(['heldBy', 'customer', 'arInvoice.sales_order'])
            ->whereNull('remittance_id')
            ->whereHas('status', fn ($q) => $q->where('slug', 'pending'))
            // A rep sees their own orders, including the money a driver is
            // still carrying for them — that is theirs to chase.
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('arInvoice.sales_order', function ($so) use ($employeeId) {
                    $so->where(function ($inner) use ($employeeId) {
                        $inner->where('sales_rep_id', $employeeId)
                            ->orWhere('added_by_id', Auth::id() ?? -1);
                    });
                });
            })
            ->orderBy('receipt_date')
            ->get()
            ->map(function ($receipt) {
                $order = optional($receipt->arInvoice)->sales_order;
                $collectedAt = $receipt->receipt_date ? Carbon::parse($receipt->receipt_date) : null;
                $mode = strtolower(trim((string) $receipt->payment_mode));

                // A handover only applies while the crew is physically carrying
                // the money and has to pass it to the rep before it can be
                // remitted. A bank transfer is already the rep's to remit, and
                // so is anything the rep is already holding, so there is nothing
                // to hand over.
                $crew = array_filter([optional($order)->driver_id, optional($order)->checker_id]);
                $needsHandover = $receipt->held_by_employee_id
                    && in_array((int) $receipt->held_by_employee_id, array_map('intval', $crew), true);

                return [
                    'receipt_id' => $receipt->id,
                    'holder' => optional($receipt->heldBy)->fullname ?? 'Unassigned',
                    'receipt_number' => $receipt->receipt_number,
                    'so_number' => optional($order)->so_number,
                    'customer' => optional($receipt->customer)->name,
                    'amount' => (float) $receipt->amount_paid,
                    'payment_mode' => $receipt->payment_mode,
                    'needs_handover' => $needsHandover,
                    'collected_at' => $collectedAt?->toDateString(),
                    'days_out' => $collectedAt ? (int) $collectedAt->startOfDay()->diffInDays(now()->startOfDay()) : null,
                    'is_external' => str_starts_with((string) optional($order)->so_number, 'SO-EXT'),
                    // A cheque or a COD transfer is not money until the bank
                    // says so, and that is worth seeing beside who holds it.
                    //
                    // Asks the shared rule rather than matching the mode alone:
                    // a transfer waits only on a COD order. Listing every mode
                    // marked a credit sale's transfer unconfirmed for good,
                    // which reads as money stuck when nothing is.
                    'confirmed' => ! Receipt::modeAwaitsBankConfirmation(
                        $receipt->payment_mode,
                        optional($order)->payment_mode
                    ) || ! is_null($receipt->confirmed_at),
                ];
            })
            ->values();
    }

    /**
     * Hand the money on: the driver gives it to the rep, or the rep to whoever
     * carries it next. Only the holder changes — the collection itself is
     * already recorded, and the remittance is what finally clears it.
     */
    public function turnOver($receiptId, $employeeId)
    {
        $receipt = Receipt::with(['status', 'arInvoice.sales_order.status', 'arInvoice.sales_order.salesRep'])->findOrFail($receiptId);

        if ($receipt->remittance_id || optional($receipt->status)->slug !== 'pending') {
            throw ValidationException::withMessages([
                'held_by_employee_id' => 'This collection has already been remitted.',
            ]);
        }

        $employee = Employee::with('user')->findOrFail($employeeId);

        // Money goes to the rep whose sale it is, or to an administrator when
        // that rep is away. Handing it to anyone else strands it: they cannot
        // remit a sale that is not theirs, and the rep cannot remit money they
        // are not holding, so only an administrator could ever clear it.
        $order = optional($receipt->arInvoice)->sales_order;
        if ($order) {
            $isTheRep = $order->sales_rep_id && (int) $employee->id === (int) $order->sales_rep_id;
            $isTheBooker = ! $order->sales_rep_id && $employee->user_id
                && (int) $employee->user_id === (int) $order->added_by_id;
            $isAdmin = $employee->user
                && app(PermissionService::class)->userHasAccess($employee->user, 'sales', null, 'admin');

            if (! $isTheRep && ! $isTheBooker && ! $isAdmin) {
                throw ValidationException::withMessages([
                    'held_by_employee_id' => $employee->fullname.' cannot take this one. It belongs to '
                        .(optional($order->salesRep)->fullname ?? 'the person who booked it')
                        .', so it goes to them or to an administrator.',
                ]);
            }
        }

        // The moment itself, not just the new holder: the remittance that
        // follows can be days later, so it cannot stand in for when the money
        // actually came in off the truck.
        $receipt->update([
            'held_by_employee_id' => $employee->id,
            'handed_over_at' => now(),
        ]);

        // The handover is what finishes a delivered, paid order: until now the
        // money was out with the driver, so the order sat in For Turnover
        // rather than claiming the business had it.
        // Deliberately narrow: this only takes an order out of For Turnover.
        // Re-deriving any other status here would drag old records backwards —
        // orders closed before the delivery rules existed have no delivery
        // stamp, so they would read as For Release and leave Closed for a
        // handover that has nothing to do with them.
        $order = optional($receipt->arInvoice)->sales_order;
        if ($order && optional($order->status)->slug === 'for-turnover' && ($statusId = $order->fresh()->settledStatusId())) {
            $order->update(['status_id' => $statusId]);
        }

        return [
            'data' => $receipt->fresh('heldBy'),
            'message' => 'Handover recorded!',
            'info' => $employee->fullname.' is now holding this collection.',
            'status' => true,
        ];
    }

    public function undepositedSummary($request)
    {
        $user = Auth::user();
        // null = a sales administrator, unrestricted. Any other value filters,
        // and -1 matches nothing: a user with no employee record sees no one's
        // sales rather than everyone's. See PermissionService::salesScopeEmployeeId.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId($user);

        $query = Remittance::whereHas('status', fn ($q) => $q->where('slug', 'liquidated'))
            ->whereNull('bank_deposit_id')
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('receipts.arInvoice.sales_order', function ($soQuery) use ($employeeId) {
                    $soQuery->where(function ($salesOrderQuery) use ($employeeId) {
                        $salesOrderQuery
                            ->where('added_by_id', Auth::id() ?? -1)
                            ->orWhere('sales_rep_id', $employeeId);
                    });
                });
            })
            ->when($request->location_id, function ($query, $location_id) {
                $query->whereHas('receipts', function ($q) use ($location_id) {
                    $q->where(function ($inner) use ($location_id) {
                        $inner->whereHas('arInvoice.sales_order', function ($soQ) use ($location_id) {
                            $soQ->where('location_id', $location_id)
                                ->orWhereNull('location_id');
                        })->orWhereDoesntHave('arInvoice');
                    });
                });
            });

        return response()->json([
            'total_amount' => (float) $query->sum('total_amount'),
            'count'        => $query->count(),
        ]);
    }

    /**
     * Exceptions are allowed to propagate so the DB::transaction wrapper in
     * HandlesTransaction rolls back. Catching them here previously committed
     * partial writes while reporting failure.
     */
    public function save($request)
    {
        $receiptIds = collect($request->receipts ?? [])
            ->filter()
            ->unique()
            ->values();

        if ($receiptIds->isEmpty()) {
            throw ValidationException::withMessages([
                'receipts' => 'Select at least one receipt to remit.',
            ]);
        }

        // A Sales Rep may now choose which of their own pending receipts to
        // remit — they no longer have to turn in every collection at once, so
        // anything they hold back simply stays as their cash on drawer. We
        // still re-check ownership here, since this endpoint otherwise trusts
        // whatever receipt ids are posted: a rep may only remit their own.
        $user = Auth::user();
        // null = a sales administrator, unrestricted. Any other value filters,
        // and -1 matches nothing: a user with no employee record sees no one's
        // sales rather than everyone's. See PermissionService::salesScopeEmployeeId.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId($user);

        if ($employeeId) {
            $ownPendingReceiptIds = $this->heldByScope(Receipt::query(), $employeeId)->pluck('id');

            if ($receiptIds->diff($ownPendingReceiptIds)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'receipts' => 'You may only remit your own pending receipts.',
                ]);
            }
        }

        // Locked for the duration of the transaction so two remittances cannot
        // claim the same receipt concurrently.
        $receipts = Receipt::whereIn('id', $receiptIds)->lockForUpdate()->get();

        if ($receipts->count() !== $receiptIds->count()) {
            throw ValidationException::withMessages([
                'receipts' => 'One or more of the selected receipts no longer exist.',
            ]);
        }

        $pendingStatusId = $this->statusId('pending');

        $hasUnavailableReceipt = $receipts->contains(function ($receipt) use ($pendingStatusId) {
            return (int) $receipt->status_id !== $pendingStatusId || ! is_null($receipt->remittance_id);
        });

        if ($hasUnavailableReceipt) {
            throw ValidationException::withMessages([
                'receipts' => 'One or more selected receipts are no longer pending.',
            ]);
        }

        // Authoritative total, computed from the receipts rather than trusted
        // from the client payload.
        $totalAmount = $receipts->sum('amount_paid');

        $forVerificationStatusId = $this->statusId('for-verification');

        $data = Remittance::create([
            'remittance_no'   => $this->series_service->get('remittance'),
            'remittance_date' => Carbon::now(),
            'summary'         => $request->summary,
            'total_amount'    => $totalAmount,
            'status_id'       => $forVerificationStatusId,
            'created_by_id'   => Auth::id(),
        ]);

        // Saved one at a time on purpose. A mass update through the query
        // builder skips model events, and the receipt's only activity-log
        // field is held_by_employee_id — so clearing custody in bulk emptied
        // it silently. The trail then read "the driver has it" and stopped,
        // with nothing to say the money ever left them. A remittance covers a
        // day's collections, so the extra writes are cheap next to losing the
        // one record of who passed what to whom.
        foreach (Receipt::whereIn('id', $receiptIds)->get() as $receipt) {
            $receipt->update([
                'status_id'     => $forVerificationStatusId,
                'remittance_id' => $data->id,
                // Handed in: nobody is carrying this money any more.
                'held_by_employee_id' => null,
            ]);
        }

        // Remitting is itself proof the money arrived, so it finishes any order
        // that was only waiting on that. Without this, an administrator taking
        // cash straight from a driver left the order in For Turnover for good:
        // the handover is what normally closes it, and there was no handover.
        //
        // Same narrow guard as the handover — only out of For Turnover, never
        // re-deriving a status that would drag an older record backwards.
        $affected = SalesOrder::whereHas('arInvoices.receipts', fn ($q) => $q->whereIn('receipts.id', $receiptIds))
            ->whereHas('status', fn ($q) => $q->where('slug', 'for-turnover'))
            ->get();

        foreach ($affected as $order) {
            if ($statusId = $order->settledStatusId()) {
                $order->update(['status_id' => $statusId]);
            }
        }

        return [
            'data'    => new RemittanceResource($data->fresh('receipts')),
            'status'  => true,
            'message' => 'Remittance saved was successful!',
            'info'    => "You've successfully saved the remittance",
        ];
    }

    public function delete($id)
    {
        $data = Remittance::with('status')->findOrFail($id);

        if ($data->status?->slug !== 'for-verification') {
            throw ValidationException::withMessages([
                'remittance' => 'Only open remittances can be deleted.',
            ]);
        }

        Receipt::where('remittance_id', $id)->update([
            'status_id'     => $this->statusId('pending'),
            'remittance_id' => null,
        ]);

        $data->delete();

        return [
            'data'    => $data,
            'status'  => true,
            'message' => 'Remittance deleted was successful!',
            'info'    => "You've successfully deleted the remittance",
        ];
    }

    public function remit($id)
    {
        $data = Remittance::with('status')->findOrFail($id);

        if ($data->status?->slug !== 'for-verification') {
            throw ValidationException::withMessages([
                'remittance' => 'Only open remittances can be marked as remitted.',
            ]);
        }

        $remittedStatusId = $this->statusId('remitted');
        $data->status_id = $remittedStatusId;
        $data->save();

        Receipt::where('remittance_id', $data->id)->update(['status_id' => $remittedStatusId]);

        return [
            'data'    => new RemittanceResource($data->fresh('receipts')),
            'status'  => true,
            'message' => 'Remittance marked as remitted!',
            'info'    => "The remittance has been submitted for approval.",
        ];
    }

    public function approve($request, $id)
    {
        $data = Remittance::with('status')->findOrFail($id);

        // A remittance may only be decided once, from the open or remitted state.
        if (! in_array($data->status?->slug, ['for-verification', 'remitted'])) {
            throw ValidationException::withMessages([
                'status' => 'Only open or remitted remittances can be approved or disapproved.',
            ]);
        }

        $isApprove = $request->status === 'Approve';

        $data->status_id      = $isApprove ? $this->statusId('liquidated') : $this->statusId('disapproved');
        $data->approved_by_id = Auth::id();
        $data->approved_at    = Carbon::now();
        $data->remarks        = $request->remarks;

        if ($isApprove && $request->received_amount !== null) {
            $data->received_amount = $request->received_amount;
            $data->variance        = round((float) $request->received_amount - (float) $data->total_amount, 2);
        }

        if ($isApprove) {
            $data->received_via = $request->received_via;
            $modes = array_filter(array_map('trim', explode(',', (string) $request->received_via)));
            $hasCheck = collect($modes)->contains(fn ($mode) => strtolower($mode) === 'check');
            $data->reference_no = $hasCheck ? $request->reference_no : null;
            $data->received_breakdown = collect($request->received_breakdown ?? [])
                ->filter(fn ($amount) => $amount !== null && $amount !== '')
                ->map(fn ($amount) => round((float) $amount, 2))
                ->toArray();
        }

        $data->save();

        if ($isApprove) {
            $this->journalEntryService->recordRemittanceApprovalEntry($data);
        }

        $receiptStatusId = $isApprove ? $this->statusId('liquidated') : $this->statusId('pending');

        $receipts = Receipt::where('remittance_id', $data->id)->get();
        foreach ($receipts as $receipt) {
            $receipt->status_id = $receiptStatusId;
            if (! $isApprove) {
                $receipt->remittance_id = null;
            }
            $receipt->save();
        }

        return [
            'data'    => new RemittanceResource($data->fresh('receipts')),
            'status'  => true,
            'message' => $isApprove ? 'Remittance verification was successful!' : 'Remittance was disapproved.',
            'info'    => $isApprove
                ? "You've successfully verified the remittance"
                : "You've disapproved the remittance",
        ];
    }

    /**
     * Fix the payment mode of one receipt still inside a remittance that is
     * awaiting verification.
     *
     * The receipt is locked into the remittance, and the audited correction
     * (ReceiptClass::correctPaymentMode) refuses a receipt that is in one — for
     * good reason. So it is lifted out, corrected through that same void +
     * re-record (which keeps the cheque register, the invoice and the ledger
     * right), and the corrected receipt is dropped back in, all in one
     * transaction. Only allowed while the remittance is still for-verification;
     * once liquidated the money has been banked and must not move.
     */
    public function correctReceiptMode($remittanceId, $receiptId, $request)
    {
        $remittance = Remittance::with('status')->findOrFail($remittanceId);

        if (optional($remittance->status)->slug !== 'for-verification') {
            throw ValidationException::withMessages([
                'payment_mode' => 'Only a remittance still awaiting verification can have a receipt re-tagged.',
            ]);
        }

        $receipt = Receipt::findOrFail($receiptId);
        if ((int) $receipt->remittance_id !== (int) $remittance->id) {
            throw ValidationException::withMessages([
                'payment_mode' => 'That receipt is not part of this remittance.',
            ]);
        }

        // Lift it out so the audited correction can run, then correct it.
        $receipt->update([
            'remittance_id' => null,
            'status_id'     => $this->statusId('pending'),
        ]);

        $new = app(\App\Services\Libraries\ReceiptClass::class)
            ->correctPaymentMode($receiptId, $request)['data'];

        // Drop the corrected receipt back in — remitted, so nobody holds it.
        $new->update([
            'remittance_id'       => $remittance->id,
            'status_id'           => $this->statusId('for-verification'),
            'held_by_employee_id' => null,
        ]);

        // The amount is unchanged, but recompute from the receipts so the stored
        // total can never drift from what the remittance actually carries.
        $remittance->update([
            'total_amount' => Receipt::where('remittance_id', $remittance->id)->sum('amount_paid'),
        ]);

        return [
            'data'    => new RemittanceResource(
                $remittance->fresh(['receipts.status', 'receipts.bankAccount', 'receipts.customer', 'status'])
            ),
            'status'  => true,
            'message' => 'Payment mode corrected.',
            'info'    => 'The receipt was re-entered with the right mode and stays on this remittance.',
        ];
    }

    public function myHoldings()
    {
        $employee = Auth::user()->employee;

        if (!$employee) {
            return response()->json(['total_amount' => 0, 'receipt_count' => 0]);
        }

        $receipts = $this->heldByScope(Receipt::query(), $employee->id)
            ->selectRaw('COUNT(*) as receipt_count, SUM(amount_paid) as total_amount')
            ->first();

        return response()->json([
            'total_amount'  => (float) ($receipts->total_amount ?? 0),
            'receipt_count' => (int)   ($receipts->receipt_count ?? 0),
        ]);
    }

    /**
     * Cash still in each sales rep's drawer — collected, not yet remitted —
     * so an administrator can see what the single "Total Cash on Hand" figure
     * is made of and whose drawer each peso sits in, now that a rep can hold
     * part of a day's collections back.
     *
     * Each rep row mirrors that rep's own "Cash on Drawer" card: their sale,
     * and the money is with them (or an old pre-custody record with no holder).
     * Money a driver is still carrying, and collections with no rep at all, are
     * bucketed on their own so the rows always reconcile to the org-wide total.
     */
    public function cashOnDrawerByRep($request)
    {
        // null = a sales administrator, unrestricted; a scoped rep only ever
        // sees their own drawer. The admin card is the only caller today, but
        // scoping keeps this honest if a rep ever reaches it.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId(Auth::user());

        $receipts = Receipt::query()
            ->whereNull('remittance_id')
            ->whereHas('status', fn ($q) => $q->where('slug', 'pending'))
            ->where(function ($q) {
                $q->whereNull('receipt_type')->orWhere('receipt_type', '!=', 'refund');
            })
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('arInvoice.sales_order', function ($so) use ($employeeId) {
                    $so->where('sales_rep_id', $employeeId)
                        ->orWhere('added_by_id', Auth::id() ?? -1);
                });
            })
            ->with(['arInvoice.sales_order.salesRep'])
            ->get();

        $reps = [];
        $inTransit  = ['total_amount' => 0.0, 'receipt_count' => 0];
        $unassigned = ['total_amount' => 0.0, 'receipt_count' => 0];

        foreach ($receipts as $receipt) {
            $order  = optional($receipt->arInvoice)->sales_order;
            $repId  = $order?->sales_rep_id;
            $heldBy = $receipt->held_by_employee_id;
            $amount = (float) $receipt->amount_paid;

            // In the rep's own drawer: their sale, and either they are holding
            // it or nobody is yet (a pre-custody record).
            if ($repId && ($heldBy === null || (int) $heldBy === (int) $repId)) {
                if (! isset($reps[$repId])) {
                    $rep = $order->salesRep;
                    $name = optional($rep)->fullname
                        ?: trim((optional($rep)->firstname ?? '') . ' ' . (optional($rep)->lastname ?? ''));
                    $reps[$repId] = [
                        'rep_id'        => (int) $repId,
                        'rep_name'      => $name !== '' ? $name : 'Sales Rep #' . $repId,
                        'total_amount'  => 0.0,
                        'receipt_count' => 0,
                    ];
                }
                $reps[$repId]['total_amount']  += $amount;
                $reps[$repId]['receipt_count'] += 1;
            } elseif ($heldBy !== null) {
                // Someone other than the owning rep is holding it — a driver or
                // checker still carrying it in from the field.
                $inTransit['total_amount']  += $amount;
                $inTransit['receipt_count'] += 1;
            } else {
                // No rep on the sale (walk-in) and nobody is holding it.
                $unassigned['total_amount']  += $amount;
                $unassigned['receipt_count'] += 1;
            }
        }

        $rows = collect($reps)->sortByDesc('total_amount')->values()->all();

        return response()->json([
            'reps'         => $rows,
            'in_transit'   => $inTransit,
            'unassigned'   => $unassigned,
            'total_amount' => round(
                collect($rows)->sum('total_amount')
                    + $inTransit['total_amount']
                    + $unassigned['total_amount'],
                2
            ),
        ]);
    }

    /**
     * Employee summary for the Remittance tab. Grouped by sales rep rather
     * than by date - shows the actual pending receipts (not yet remitted)
     * and pending AR invoices (balance_due > 0) each employee is holding,
     * instead of a status-count tally.
     */
    public function summary($request)
    {
        $user = Auth::user();
        // null = a sales administrator, unrestricted. Any other value filters,
        // and -1 matches nothing: a user with no employee record sees no one's
        // sales rather than everyone's. See PermissionService::salesScopeEmployeeId.
        $employeeId = app(PermissionService::class)->salesScopeEmployeeId($user);

        $from = $request->from
            ? Carbon::parse($request->from)->startOfDay()
            : Carbon::now()->startOfMonth()->startOfDay();

        $to = $request->to
            ? Carbon::parse($request->to)->endOfDay()
            : Carbon::now()->endOfMonth()->endOfDay();

        $cancelledId = ListStatus::getBySlug('cancelled')?->id ?? 0;

        $pendingReceipts = Receipt::whereNull('remittance_id')
            ->whereHas('status', fn ($q) => $q->where('slug', 'pending'))
            ->where(function ($query) {
                $query->whereNull('receipt_type')
                    ->orWhere('receipt_type', '!=', 'refund');
            })
            ->whereBetween('receipt_date', [$from, $to])
            ->with(['arInvoice.sales_order.customer'])
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('arInvoice.sales_order', fn ($q) => $q->where('sales_rep_id', $employeeId));
            })
            ->get()
            ->groupBy(fn ($r) => optional($r->arInvoice?->sales_order)->sales_rep_id ?? 0);

        $pendingArInvoices = ArInvoice::where('balance_due', '>', 0)
            ->where('status_id', '!=', $cancelledId)
            ->whereBetween('invoice_date', [$from, $to])
            ->with(['sales_order.customer'])
            ->when($employeeId, function ($query) use ($employeeId) {
                $query->whereHas('sales_order', fn ($q) => $q->where('sales_rep_id', $employeeId));
            })
            ->get()
            ->groupBy(fn ($ai) => optional($ai->sales_order)->sales_rep_id ?? 0);

        $repIds = $pendingReceipts->keys()->merge($pendingArInvoices->keys())->unique()->filter();

        $employees = Employee::whereIn('id', $repIds)->get()->keyBy('id');

        $rows = $repIds->map(function ($repId) use ($pendingReceipts, $pendingArInvoices, $employees) {
            $receipts = $pendingReceipts->get($repId, collect());
            $invoices = $pendingArInvoices->get($repId, collect());
            $employee = $employees->get($repId);

            return [
                'rep_id'                => $repId,
                'rep_name'              => $employee?->fullname ?? 'Unassigned',
                'pending_receipt_count' => $receipts->count(),
                'pending_receipt_total' => (float) $receipts->sum('amount_paid'),
                'pending_receipts'      => $receipts->map(fn ($r) => [
                    'id'             => $r->id,
                    'receipt_number' => $r->receipt_number,
                    'receipt_date'   => $r->receipt_date,
                    'so_number'      => optional($r->arInvoice?->sales_order)->so_number,
                    'customer_name'  => optional($r->arInvoice?->sales_order?->customer)->name ?? 'Walk-in Customer',
                    'amount_paid'    => (float) $r->amount_paid,
                ])->values(),
                'pending_ar_count'      => $invoices->count(),
                'pending_ar_total'      => (float) $invoices->sum('balance_due'),
                'pending_ar_invoices'   => $invoices->map(fn ($ai) => [
                    'id'              => $ai->id,
                    'invoice_number'  => $ai->invoice_number,
                    'invoice_date'    => $ai->invoice_date,
                    'due_date'        => $ai->due_date,
                    'so_number'       => optional($ai->sales_order)->so_number,
                    'customer_name'   => optional($ai->sales_order?->customer)->name ?? 'Walk-in Customer',
                    'balance_due'     => (float) $ai->balance_due,
                ])->values(),
            ];
        })
        ->sortByDesc(fn ($row) => $row['pending_receipt_total'] + $row['pending_ar_total'])
        ->values();

        return response()->json([
            'data' => $rows,
            'from' => $from->toDateString(),
            'to'   => $to->toDateString(),
        ]);
    }

}
