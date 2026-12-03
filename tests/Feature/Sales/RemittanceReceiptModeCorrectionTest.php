<?php

namespace Tests\Feature\Sales;

use App\Models\ArInvoice;
use App\Models\Check;
use App\Models\ListStatus;
use App\Models\Receipt;
use App\Models\Remittance;
use App\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Sales\Concerns\BuildsCodOrders;
use Tests\TestCase;

/**
 * Fixing a receipt's payment mode while the remittance is still being verified.
 *
 * The receipt is locked into the remittance, so the correction lifts it out,
 * runs the same audited void + re-record used before a remittance exists, and
 * drops the corrected receipt back in — keeping the cheque register, the
 * invoice and the ledger right, and the remittance total intact.
 */
class RemittanceReceiptModeCorrectionTest extends TestCase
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

    private function forVerificationRemittanceWith(Receipt $receipt): Remittance
    {
        $statusId = ListStatus::firstOrCreate(['slug' => 'for-verification'], [
            'name' => 'For Verification', 'text_color' => '#fff', 'bg_color' => '#333',
        ])->id;

        $remittance = Remittance::create([
            'remittance_no'   => 'RM-TEST-'.$receipt->id,
            'remittance_date' => now(),
            'summary'         => [],
            'total_amount'    => $receipt->amount_paid,
            'status_id'       => $statusId,
            'created_by_id'   => $this->user->id,
        ]);

        $receipt->update([
            'remittance_id'       => $remittance->id,
            'status_id'           => $statusId,
            'held_by_employee_id' => null,
        ]);

        return $remittance;
    }

    public function test_a_receipt_on_a_remittance_can_be_retagged_cash_to_transfer(): void
    {
        $receipt = $this->collectedCashAtTheDoor();
        $remittance = $this->forVerificationRemittanceWith($receipt);
        $bank = $this->fixtureBank();
        $totalBefore = (float) $remittance->total_amount;

        $this->actingAs($this->user)
            ->putJson("/remittances/{$remittance->id}/receipts/{$receipt->id}/correct-mode", [
                'payment_mode' => 'Bank Transfer',
                'bank_account_id' => $bank->id,
                'reason' => 'Rep tagged a transfer as cash.',
            ])
            ->assertOk();

        // The wrong one is voided and off the remittance.
        $receipt->refresh();
        $this->assertSame('voided', optional($receipt->status)->slug);
        $this->assertNull($receipt->remittance_id);

        // The corrected one is on the remittance with the right mode and bank.
        $new = Receipt::where('remittance_id', $remittance->id)->firstOrFail();
        $this->assertNotSame($receipt->id, $new->id);
        $this->assertSame('Bank Transfer', $new->payment_mode);
        $this->assertSame($bank->id, $new->bank_account_id);
        $this->assertSame('for-verification', optional($new->status)->slug);

        // Still awaiting verification; the total is unchanged.
        $remittance->refresh();
        $this->assertSame('for-verification', optional($remittance->status)->slug);
        $this->assertEqualsWithDelta($totalBefore, (float) $remittance->total_amount, 0.01);
    }

    public function test_retagging_to_cheque_registers_it_and_leaves_it_unapplied(): void
    {
        $receipt = $this->collectedCashAtTheDoor();
        $invoice = ArInvoice::findOrFail($receipt->ar_invoice_id);
        $balanceWhenCash = (float) $invoice->fresh()->balance_due;
        $remittance = $this->forVerificationRemittanceWith($receipt);
        $bank = $this->fixtureBank();

        $this->actingAs($this->user)
            ->putJson("/remittances/{$remittance->id}/receipts/{$receipt->id}/correct-mode", [
                'payment_mode' => 'Check',
                'bank_account_id' => $bank->id,
                'reference_number' => 'CHK-00123',
                'check_date' => now()->toDateString(),
                'reason' => 'It was actually a cheque.',
            ])
            ->assertOk();

        $new = Receipt::where('remittance_id', $remittance->id)->firstOrFail();
        $this->assertSame('Check', $new->payment_mode);
        $this->assertSame('CHK-00123', $new->reference_number);

        // The cheque is on the register, pending.
        $this->assertDatabaseHas('checks', [
            'source_type' => Receipt::class,
            'source_id'   => $new->id,
            'direction'   => Check::DIRECTION_RECEIVED,
            'status'      => Check::STATUS_PENDING,
        ]);

        // A cheque is not money until it clears, so the amount the cash had paid
        // off goes back onto the invoice balance.
        $this->assertEqualsWithDelta(
            $balanceWhenCash + (float) $new->amount_paid,
            (float) $invoice->fresh()->balance_due,
            0.01
        );
    }

    public function test_a_liquidated_remittance_is_not_retaggable(): void
    {
        $receipt = $this->collectedCashAtTheDoor();
        $remittance = $this->forVerificationRemittanceWith($receipt);

        $liquidated = ListStatus::firstOrCreate(['slug' => 'liquidated'], [
            'name' => 'Liquidated', 'text_color' => '#fff', 'bg_color' => '#333',
        ])->id;
        $remittance->update(['status_id' => $liquidated]);

        $this->actingAs($this->user)
            ->putJson("/remittances/{$remittance->id}/receipts/{$receipt->id}/correct-mode", [
                'payment_mode' => 'Bank Transfer',
                'bank_account_id' => $this->fixtureBank()->id,
                'reason' => 'too late',
            ])
            ->assertStatus(422);
    }
}
