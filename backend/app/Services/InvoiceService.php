<?php

namespace App\Services;

use App\Events\RestaurantUpdated;
use App\Models\DiningSession;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Money;
use App\Support\RestaurantRealtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceService
{
    public function __construct(private readonly DiningSessionTimelineService $timeline) {}

    public function void(Invoice $invoice, string $reason, User $user): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $user) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $session = $invoice->dining_session_id
                ? DiningSession::query()->lockForUpdate()->find($invoice->dining_session_id)
                : null;
            if ($invoice->paid_amount > 0) {
                throw ValidationException::withMessages(['invoice' => ['Refund payments before voiding an invoice.']]);
            } if ($invoice->status !== 'issued') {
                throw ValidationException::withMessages(['invoice' => ['Only issued invoices can be voided.']]);
            } $invoice->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
            if ($session) {
                $this->timeline->recordAfterCommit($session, 'invoice.voided', $user, [
                    'invoice_number' => $invoice->invoice_number,
                    'reason' => $reason,
                ], ['invoice_id' => $invoice->id], $invoice->voided_at, "invoice-voided:{$invoice->id}");
            }
            app(InvoiceReceivableService::class)->void($invoice);
            if ($session && $session->status !== 'closed') {
                $session->update(['status' => 'closed', 'closed_at' => now()]);
                $session->loadMissing('diningTable', 'waiter', 'joinedTables:id,name');
                $ids = $session->memberTableIds();
                $payload = RestaurantRealtime::payload($session, ['invoice_id' => $invoice->id, 'voided' => true, 'joined_table_ids' => $ids]);
                foreach ($ids as $tableId) {
                    RestaurantUpdated::dispatch('table_closed', $invoice->hotel_id, $invoice->outlet_id, $tableId, $session->id, null, null, $session->waiter_id, null, $payload);
                }
                $this->timeline->recordAfterCommit($session, 'session.closed', $user, [
                    'invoice_number' => $invoice->invoice_number,
                    'reason' => 'invoice_voided',
                ], ['invoice_id' => $invoice->id], $session->closed_at, "session-closed:{$session->id}:{$invoice->id}");
                $session->joinedTables()->detach();
            }
            ReportService::invalidateDashboard($invoice->hotel_id);
            OpenBillSnapshotService::queue($invoice->hotel_id);

            return $invoice->fresh()->load('diningSession.diningTable');
        });
    }

    public function reopen(Invoice $invoice, string $reason, User $user): DiningSession
    {
        return DB::transaction(function () use ($invoice, $reason, $user) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $session = $invoice->dining_session_id
                ? DiningSession::query()->lockForUpdate()->find($invoice->dining_session_id)
                : null;
            if ($session === null) {
                throw ValidationException::withMessages(['invoice' => ['This bill is not linked to an open table or parcel.']]);
            }
            if (Money::toMinor($invoice->paid_amount) > 0) {
                throw ValidationException::withMessages(['invoice' => ['Refund payments before correcting this bill.']]);
            }
            if ($invoice->status !== 'issued') {
                throw ValidationException::withMessages(['invoice' => ['Only an unpaid issued bill can be corrected.']]);
            }
            $released = $invoice->receivable()->whereIn('status', ['open', 'settled'])->exists() && $session->status === 'closed';
            $invoice->update(['status' => 'voided', 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
            $this->timeline->recordAfterCommit($session, 'invoice.reopened', $user, [
                'invoice_number' => $invoice->invoice_number,
                'reason' => $reason,
            ], ['invoice_id' => $invoice->id], $invoice->voided_at, "invoice-reopened:{$invoice->id}");
            app(InvoiceReceivableService::class)->void($invoice);
            $session->update($released
                ? ['correction_of_invoice_id' => $invoice->id]
                : ['status' => 'occupied', 'closed_at' => null, 'correction_of_invoice_id' => $invoice->id]);
            ReportService::invalidateDashboard($invoice->hotel_id);
            $session->loadMissing('diningTable', 'waiter', 'orders.items', 'joinedTables:id,name');
            if (! $released) {
                RestaurantRealtime::dispatchToMembers('invoice_reopened', $session, [
                    'invoice_id' => $invoice->id,
                    'voided' => true,
                    'session_status' => 'occupied',
                ]);
            }
            OpenBillSnapshotService::queue($invoice->hotel_id);

            return $session->fresh()->load('diningTable', 'waiter', 'orders.items', 'invoice');
        });
    }

    public function reprint(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $invoice->increment('reprint_count');
            $invoice->update(['last_reprinted_at' => now()]);

            return $invoice->fresh();
        });
    }
}
