<?php

namespace Tests\Feature\Sales;

use App\Models\ArInvoice;
use App\Models\Receipt;
use App\Models\SalesOrder;
use App\Models\SalesOrderIncentive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Sales\Concerns\BuildsCodOrders;
use Tests\TestCase;

/**
 * Fixing a payment recorded under the wrong mode.
 *
 * The mode is not a label — it decides custody, bank routing and the ledger —
 * so a correction voids the wrong receipt (kept, with a reason) and records the
 * collection again with the right mode. Cash and Bank Transfer both rest in
 * Undeposited Collections until the remittance is verified, so the swap leaves
 * the invoice exactly where it was.
 */
class PaymentModeCorrectionTest extends TestCase
{
    use BuildsCodOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCodFixture();
        $this->grantArInvoiceAccess($this->user);
        $this->grantReceiptAccess($this->user);
        $this->grantReceiptApproval($this->user);
    }

    /** A COD order delivered and paid in cash at the door. */
    private function collectedCashAtTheDoor(): Receipt
    {
        $this->postCod()->assertSessionHasNoErrors();
        $order = SalesOrder::latest('id')->firstOrFail();

        $this->actingAs($this->user)->put('/sales-orders/'.$order->id, [
            'action' => 'mark-delivered',
            'delivered_at' => now()->toDateString(),
            'collected_amount' => 3000,
            'collected_mode' => 'Cash',
        ])->assertSessionHasNoErrors();

        return Receipt::latest('id')->firstOrFail();
    }

    public function test_a_cash_receipt_can_be_corrected_to_bank_transfer(): void
    {
        $receipt = $this->collectedCashAtTheDoor();
        $this->assertSame('Cash', $receipt->payment_mode);

        $holder = $receipt->held_by_employee_id;
        $invoice = ArInvoice::findOrFail($receipt->ar_invoice_id);
        $balanceBefore = (float) $invoice->fresh()->balance_due;
        $bank = $this->fixtureBank();

        $this->actingAs($this->user)
            ->putJson('/receipts/'.$receipt->id.'/correct-mode', [
                'payment_mode' => 'Bank Transfer',
                'bank_account_id' => $bank->id,
                'reason' => 'Rep tagged a bank transfer as cash.',
            ])
            ->assertOk();

        // The wrong one is voided, kept on the record, and logged.
        $receipt->refresh();
        $this->assertSame('voided', optional($receipt->status)->slug);
        $this->assertNull($receipt->held_by_employee_id);
        $this->assertDatabaseHas('void_receipts', ['receipt_id' => $receipt->id]);

        // A new receipt carries the corrected mode, the named bank, the same
        // amount and the same holder, and is pending once more.
        $new = Receipt::where('id', '!=', $receipt->id)
            ->where('ar_invoice_id', $receipt->ar_invoice_id)
            ->latest('id')->firstOrFail();
        $this->assertSame('Bank Transfer', $new->payment_mode);
        $this->assertSame($bank->id, $new->bank_account_id);
        $this->assertSame($holder, $new->held_by_employee_id);
        $this->assertSame('pending', optional($new->status)->slug);
        $this->assertEqualsWithDelta((float) $receipt->amount_paid, (float) $new->amount_paid, 0.01);

        // Undo-then-redo leaves the invoice exactly where it was.
        $this->assertEqualsWithDelta($balanceBefore, (float) $invoice->fresh()->balance_due, 0.01);

        // The re-record must not quietly mint a sales incentive — a COD
        // collection never creates one, so correcting a mode must not either.
        $this->assertSame(0, SalesOrderIncentive::where('sales_order_id', $invoice->sales_order_id)->count());
    }

    public function test_cheque_corrections_are_refused_here(): void
    {
        $receipt = $this->collectedCashAtTheDoor();

        $this->actingAs($this->user)
            ->putJson('/receipts/'.$receipt->id.'/correct-mode', [
                'payment_mode' => 'Check',
                'reason' => 'should be refused',
            ])
            ->assertStatus(422);
    }

    public function test_a_rep_without_approver_cannot_correct_a_mode(): void
    {
        $receipt = $this->collectedCashAtTheDoor();

        $rep = $this->encoder();
        $this->grantReceiptAccess($rep); // encoder on receipts, but not approver

        $this->actingAs($rep)
            ->putJson('/receipts/'.$receipt->id.'/correct-mode', [
                'payment_mode' => 'Bank Transfer',
                'bank_account_id' => $this->fixtureBank()->id,
                'reason' => 'not allowed',
            ])
            ->assertForbidden();
    }
}
