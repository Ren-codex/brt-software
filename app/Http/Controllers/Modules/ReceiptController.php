<?php

namespace App\Http\Controllers\Modules;

use App\Models\Receipt;
use App\Models\ArInvoice;
use App\Models\ListStatus;
use Illuminate\Http\Request;
use App\Services\DropdownClass;
use App\Services\Libraries\ReceiptClass;
use App\Traits\HandlesTransaction;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Resources\Libraries\ReceiptResource;
use App\Services\PrintClass;
use App\Services\Modules\ArInvoiceClass;

class ReceiptController extends Controller
{
    use HandlesTransaction;
    use \App\Traits\AuthorizesPermission;
    public $receipt,$dropdown, $print;

    public function __construct(ReceiptClass $receipt, DropdownClass $dropdown, PrintClass $print, private ArInvoiceClass $arInvoice){
        $this->dropdown = $dropdown;
        $this->receipt = $receipt;
        $this->print = $print;
    }


    public function index(Request $request){
        $this->authorizePermission('sales', 'receipts', 'view');

        switch($request->option){
            case 'lists':
                return $this->receipt->lists($request);
            break;
            case 'dashboard':
                return $this->receipt->dashboard();
            break;
            default:
                return inertia('Modules/Sales/Index', [
                    'dropdowns' => [
                        'customers' => $this->dropdown->customers(),
                        'statuses' => $this->dropdown->statuses(),
                    ]
                ]);
            break;
        }
    }

    public function store(Request $request){
        $this->authorizePermission('sales', 'receipts', 'encoder');

        $result = $this->handleTransaction(function () use ($request) {
            return $this->receipt->save($request);
        });

        return back()->with([
            'data' => $result['data'],
            'message' => $result['message'],
            'info' => $result['info'],
            'status' => $result['status'],
        ]);
    }

    public function show($id, Request $request)
    {
        $this->authorizePermission('sales', 'receipts', 'view');

        if ($request->option === 'detail') {
            return new ReceiptResource($this->receipt->show($id));
        }
        return $this->print->print($id, $request);
    }


    public function update(Request $request, $id){
        $this->authorizePermission('sales', 'receipts', 'encoder');

        $request->merge(['id' => $id]);
        $result = $this->handleTransaction(function () use ($request) {
            return $this->receipt->update($request);
        });

        return back()->with([
            'data' => $result['data'],
            'message' => $result['message'],
            'info' => $result['info'],
            'status' => $result['status'],
        ]);
    }

    public function turnOver($id, Request $request)
    {
        $this->authorizePermission('sales', 'receipts', 'encoder');

        $request->validate([
            'held_by_employee_id' => 'nullable|exists:employees,id',
        ]);

        // Whoever is signed in is the one taking the money: it is their
        // account recording it and their name the transaction sits under, so
        // there is nothing to choose. An id may still be passed for an
        // administrator recording a handover between two other people.
        $holder = $request->input('held_by_employee_id') ?: optional(auth()->user()->employee)->id;

        if (! $holder) {
            $message = 'Your account is not linked to an employee, so the money cannot be recorded against you.';

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'status' => false], 422)
                : back()->withErrors(['held_by_employee_id' => $message]);
        }

        $result = $this->handleTransaction(function () use ($id, $holder) {
            return app(\App\Services\Modules\RemittanceClass::class)->turnOver($id, $holder);
        });

        if (! ($result['status'] ?? false)) {
            $message = $result['info'] ?? 'Unable to record this handover.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'status' => false], 422);
            }

            return back()->withErrors(['held_by_employee_id' => $message]);
        }

        // The panel that calls this is a plain table, not an Inertia page, so it
        // asks for JSON and refreshes itself.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['message'],
                'info' => $result['info'],
                'status' => true,
            ]);
        }

        return back()->with([
            'message' => $result['message'],
            'info' => $result['info'],
            'status' => $result['status'],
        ]);
    }

    public function confirmCheck($id, Request $request)
    {
        // Confirming is the one irreversible step here: it moves the invoice
        // balance and posts to the ledger in the same breath. Saying the money
        // arrived in the bank is not the same job as collecting it, and the rep
        // who chased the payment should not also be the one who vouches for it
        // — so this asks for approver rather than the encoder grant a rep has.
        $this->authorizePermission('sales', 'receipts', 'approver');

        $result = $this->handleTransaction(function () use ($id, $request) {
            return $this->arInvoice->confirmCheck($id, $request->input('bank_name'), $request->input('check_date'));
        });

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $result['data'],
                'message' => $result['message'],
                'info' => $result['info'],
                'status' => $result['status'],
            ]);
        }

        return back()->with([
            'data' => $result['data'],
            'message' => $result['message'],
            'info' => $result['info'],
            'status' => $result['status'],
        ]);
    }

    /**
     * Undo a payment recorded wrongly — usually the mode, which decides
     * custody and whether the bank has to confirm it.
     *
     * Held to approver, the same grant that confirms a cheque cleared: this
     * reverses money already recorded, so it sits above the encoder who typed
     * it. A rep cannot undo their own collection.
     */
    public function void($id, Request $request)
    {
        $this->authorizePermission('sales', 'receipts', 'approver');

        $request->validate([
            'reason' => 'required|string|max:300',
        ]);

        $result = $this->handleTransaction(fn () => $this->receipt->void($id, $request->reason));

        return response()->json($result, ($result['status'] ?? true) ? 200 : 422);
    }

    /**
     * Fix a payment recorded under the wrong mode. Voids the receipt (kept on
     * the record, with a reason) and re-records it with the right mode in one
     * transaction. Approver-gated, like void — a rep cannot re-mode their own
     * collection.
     */
    public function correctMode($id, Request $request)
    {
        $this->authorizePermission('sales', 'receipts', 'approver');

        $request->validate([
            'payment_mode'    => 'required|string|in:Cash,Bank Transfer',
            'bank_account_id' => 'required_if:payment_mode,Bank Transfer|nullable|integer|exists:bank_accounts,id',
            'reason'          => 'required|string|max:300',
        ]);

        $result = $this->handleTransaction(fn () => $this->receipt->correctPaymentMode($id, $request));

        return response()->json($result, ($result['status'] ?? true) ? 200 : 422);
    }

    public function destroy($id){
        $this->authorizePermission('sales', 'receipts', 'admin');

        $result = $this->handleTransaction(function () use ($id) {
            return $this->receipt->delete($id);
        });

        return back()->with([
            'data' => $result['data'],
            'message' => $result['message'],
            'info' => $result['info'],
            'status' => $result['status'],
        ]);
    }


}
