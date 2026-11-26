<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentType;
use App\Models\DailyMoneyRegister;
use App\Models\Hotel;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\MoneyTransfer;
use App\Models\Payment;
use App\Support\HotelDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class DailyMoneyRegisterService
{
    /** @return array<string, mixed> */
    public function overview(Hotel $hotel, int $outletId, string $from, string $to): array
    {
        $today = HotelDate::businessDate($hotel);
        $effectiveTo = CarbonImmutable::parse($to)->greaterThan(CarbonImmutable::parse($today)) ? $today : $to;
        $priorOnline = DailyMoneyRegister::query()
            ->where('hotel_id', $hotel->id)->where('outlet_id', $outletId)
            ->whereDate('business_date', '<', $from)->whereNotNull('actual_online')
            ->latest('business_date')->first();
        $priorCash = DailyMoneyRegister::query()
            ->where('hotel_id', $hotel->id)->where('outlet_id', $outletId)
            ->whereDate('business_date', '<', $from)->whereNotNull('actual_cash')
            ->latest('business_date')->first();
        $calculationStarts = [CarbonImmutable::parse($from)->startOfDay()];
        if ($priorOnline) {
            $calculationStarts[] = $priorOnline->business_date->addDay()->startOfDay();
        }
        if ($priorCash) {
            $calculationStarts[] = $priorCash->business_date->addDay()->startOfDay();
        }
        $calculationFrom = collect($calculationStarts)
            ->sortBy(fn ($date) => $date->getTimestamp())
            ->first()
            ->toDateString();
        $onlineAnchorDate = $priorOnline?->business_date?->toDateString();
        $cashAnchorDate = $priorCash?->business_date?->toDateString();
        $carriedOnline = $priorOnline ? Money::toMinor($priorOnline->actual_online) : 0;
        $carriedCash = $priorCash ? Money::toMinor($priorCash->actual_cash) : 0;
        $carriedUnclassified = 0;

        $collections = [];
        foreach ($this->payments($hotel, $outletId, $calculationFrom, $effectiveTo) as $payment) {
            $date = HotelDate::businessDate($hotel, $payment->paid_at);
            $method = $payment->method === 'cash' ? 'cash' : 'online';
            $collections[$date] ??= ['online' => 0, 'cash' => 0];
            $collections[$date][$method] += Money::toMinor($payment->amount);
        }

        $ledger = LedgerEntry::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->whereBetween('occurred_on', [$calculationFrom, $effectiveTo.' 23:59:59'])
            ->selectRaw('occurred_on, type, payment_method, SUM(amount) as amount')
            ->groupBy('occurred_on', 'type', 'payment_method')
            ->get();
        $expenses = [];
        $income = [];
        $expenseMethods = ['cash' => 0, 'online' => 0, 'unspecified' => 0];
        foreach ($ledger as $entry) {
            $date = CarbonImmutable::parse($entry->occurred_on)->toDateString();
            $method = $entry->payment_method === 'cash' ? 'cash' : ($entry->payment_method === 'upi' ? 'online' : 'unclassified');
            $minor = Money::toMinor($entry->amount);
            if ($entry->type === 'income') {
                $income[$date] ??= ['online' => 0, 'cash' => 0, 'unclassified' => 0];
                $income[$date][$method] += $minor;
            } else {
                $expenses[$date] ??= ['online' => 0, 'cash' => 0, 'unclassified' => 0];
                $expenses[$date][$method] += $minor;
                if ($date >= $from) {
                    $expenseMethods[$method === 'unclassified' ? 'unspecified' : $method] += $minor;
                }
            }
        }

        $transferModels = MoneyTransfer::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->whereBetween('business_date', [$calculationFrom, $effectiveTo.' 23:59:59'])
            ->with(['creator:id,name', 'updater:id,name'])
            ->orderByDesc('business_date')->orderByDesc('id')->get();
        $transfers = [];
        foreach ($transferModels as $transfer) {
            $date = $transfer->business_date->toDateString();
            $transfers[$date] ??= ['cash_to_online' => 0, 'online_to_cash' => 0];
            $transfers[$date][$transfer->direction] += Money::toMinor($transfer->amount);
        }

        $registers = DailyMoneyRegister::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->whereBetween('business_date', [$calculationFrom, $effectiveTo.' 23:59:59'])
            ->with(['creator:id,name', 'updater:id,name'])
            ->get()
            ->keyBy(fn (DailyMoneyRegister $register) => $register->business_date->toDateString());

        $rows = [];
        $periodCollections = 0;
        $periodCollectionsOnline = 0;
        $periodCollectionsCash = 0;
        $periodExpenses = 0;
        $periodIncome = 0;
        $cursor = CarbonImmutable::parse($calculationFrom)->startOfDay();
        $last = CarbonImmutable::parse($effectiveTo)->startOfDay();
        while ($cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->toDateString();
            $received = $collections[$date] ?? ['online' => 0, 'cash' => 0];
            $expense = $expenses[$date] ?? ['online' => 0, 'cash' => 0, 'unclassified' => 0];
            $otherIncome = $income[$date] ?? ['online' => 0, 'cash' => 0, 'unclassified' => 0];
            $transfer = $transfers[$date] ?? ['cash_to_online' => 0, 'online_to_cash' => 0];
            $openingOnline = $carriedOnline;
            $openingCash = $carriedCash;
            $openingUnclassified = $carriedUnclassified;
            $calculateOnline = $onlineAnchorDate === null || $date > $onlineAnchorDate;
            $calculateCash = $cashAnchorDate === null || $date > $cashAnchorDate;
            $expectedOnline = $calculateOnline
                ? $openingOnline + $received['online'] + $otherIncome['online'] - $expense['online'] + $transfer['cash_to_online'] - $transfer['online_to_cash']
                : $openingOnline;
            $expectedCash = $calculateCash
                ? $openingCash + $received['cash'] + $otherIncome['cash'] - $expense['cash'] - $transfer['cash_to_online'] + $transfer['online_to_cash']
                : $openingCash;
            $expectedUnclassified = $openingUnclassified + $otherIncome['unclassified'] - $expense['unclassified'];
            $receivedTotal = $received['online'] + $received['cash'];
            $expenseTotal = $expense['online'] + $expense['cash'] + $expense['unclassified'];
            $incomeTotal = $otherIncome['online'] + $otherIncome['cash'] + $otherIncome['unclassified'];
            $openingTotal = $openingOnline + $openingCash + $openingUnclassified;
            $expected = $expectedOnline + $expectedCash + $expectedUnclassified;
            /** @var DailyMoneyRegister|null $register */
            $register = $registers->get($date);
            $actualOnline = $register?->actual_online !== null ? Money::toMinor($register->actual_online) : null;
            $actualCash = $register?->actual_cash !== null ? Money::toMinor($register->actual_cash) : null;
            $actualTotal = $register ? ($actualOnline ?? 0) + ($actualCash ?? 0) : null;
            $completeBalance = $actualOnline !== null && $actualCash !== null;
            $difference = $completeBalance ? $actualTotal - $expected : null;
            $onlineDifference = $actualOnline === null ? null : $actualOnline - $expectedOnline;
            $cashDifference = $actualCash === null ? null : $actualCash - $expectedCash;
            $hasUnclassified = $openingUnclassified !== 0 || $expense['unclassified'] !== 0 || $otherIncome['unclassified'] !== 0;
            $status = ! $register
                ? 'not_entered'
                : (! $completeBalance
                    ? 'partial'
                    : ($hasUnclassified
                        ? 'needs_classification'
                        : (($difference === 0 && ($onlineDifference !== 0 || $cashDifference !== 0))
                            ? 'channel_mismatch'
                            : ($difference === 0 ? 'matched' : ($difference < 0 ? 'short' : 'over')))));

            if ($date >= $from) {
                $rows[] = [
                    'business_date' => $date,
                    'opening' => $this->breakdown($openingOnline, $openingCash, $openingUnclassified),
                    'received' => $this->breakdown($received['online'], $received['cash']),
                    'expenses_breakdown' => $this->breakdown($expense['online'], $expense['cash'], $expense['unclassified']),
                    'other_income_breakdown' => $this->breakdown($otherIncome['online'], $otherIncome['cash'], $otherIncome['unclassified']),
                    'transfers_breakdown' => [
                        'cash_to_online' => Money::fromMinor($transfer['cash_to_online']),
                        'online_to_cash' => Money::fromMinor($transfer['online_to_cash']),
                    ],
                    'system_closing' => $this->breakdown($expectedOnline, $expectedCash, $expectedUnclassified),
                    'counted_closing' => [
                        'online' => $actualOnline === null ? null : Money::fromMinor($actualOnline),
                        'cash' => $actualCash === null ? null : Money::fromMinor($actualCash),
                        'total' => $actualTotal === null ? null : Money::fromMinor($actualTotal),
                    ],
                    'variance' => [
                        'online' => $onlineDifference === null ? null : Money::fromMinor($onlineDifference),
                        'cash' => $cashDifference === null ? null : Money::fromMinor($cashDifference),
                        'total' => $difference === null ? null : Money::fromMinor($difference),
                    ],
                    // Backward-compatible totals for existing clients.
                    'yesterday_total' => Money::fromMinor($openingTotal),
                    'collections' => Money::fromMinor($receivedTotal),
                    'expenses' => Money::fromMinor($expenseTotal),
                    'other_income' => Money::fromMinor($incomeTotal),
                    'expected_total' => Money::fromMinor($expected),
                    'register_id' => $register?->id,
                    'actual_online' => $actualOnline === null ? null : Money::fromMinor($actualOnline),
                    'actual_cash' => $actualCash === null ? null : Money::fromMinor($actualCash),
                    'actual_total' => $actualTotal === null ? null : Money::fromMinor($actualTotal),
                    'difference' => $difference === null ? null : Money::fromMinor($difference),
                    'status' => $status,
                    'notes' => $register?->notes,
                    'created_by' => $register?->creator ? ['id' => $register->creator->id, 'name' => $register->creator->name] : null,
                    'updated_by' => $register?->updater ? ['id' => $register->updater->id, 'name' => $register->updater->name] : null,
                ];

                $periodCollections += $receivedTotal;
                $periodCollectionsOnline += $received['online'];
                $periodCollectionsCash += $received['cash'];
                $periodExpenses += $expenseTotal;
                $periodIncome += $incomeTotal;
            }

            $carriedOnline = $actualOnline ?? $expectedOnline;
            $carriedCash = $actualCash ?? $expectedCash;
            $carriedUnclassified = $completeBalance ? 0 : $expectedUnclassified;
            $cursor = $cursor->addDay();
        }

        $latest = $registers
            ->filter(fn (DailyMoneyRegister $register) => $register->business_date->toDateString() >= $from)
            ->sortByDesc(fn (DailyMoneyRegister $register) => $register->business_date->toDateString())->first();
        $calculation = collect($rows)->firstWhere('business_date', $today) ?? end($rows) ?: null;

        return [
            'period' => compact('from', 'to'),
            'outlet_id' => $outletId,
            'summary' => [
                'collections' => Money::fromMinor($periodCollections),
                'collection_methods' => [
                    'online' => Money::fromMinor($periodCollectionsOnline),
                    'cash' => Money::fromMinor($periodCollectionsCash),
                ],
                'expenses' => Money::fromMinor($periodExpenses),
                'expense_methods' => [
                    'cash' => Money::fromMinor($expenseMethods['cash']),
                    'online' => Money::fromMinor($expenseMethods['online']),
                    'unspecified' => Money::fromMinor($expenseMethods['unspecified']),
                ],
                'other_income' => Money::fromMinor($periodIncome),
                'actual_online' => $latest?->actual_online !== null ? Money::fromMinor(Money::toMinor($latest->actual_online)) : null,
                'actual_cash' => $latest?->actual_cash !== null ? Money::fromMinor(Money::toMinor($latest->actual_cash)) : null,
            ],
            'calculation' => $calculation,
            'rows' => array_reverse($rows),
            'transfers' => $transferModels
                ->filter(fn (MoneyTransfer $transfer) => $transfer->business_date->toDateString() >= $from)
                ->values()
                ->map(fn (MoneyTransfer $transfer) => [
                    'id' => $transfer->id,
                    'hotel_id' => $transfer->hotel_id,
                    'outlet_id' => $transfer->outlet_id,
                    'business_date' => $transfer->business_date->toDateString(),
                    'direction' => $transfer->direction,
                    'amount' => Money::fromMinor(Money::toMinor($transfer->amount)),
                    'note' => $transfer->note,
                    'creator' => $transfer->creator ? ['id' => $transfer->creator->id, 'name' => $transfer->creator->name] : null,
                    'updater' => $transfer->updater ? ['id' => $transfer->updater->id, 'name' => $transfer->updater->name] : null,
                    'created_at' => $transfer->created_at?->toISOString(),
                    'updated_at' => $transfer->updated_at?->toISOString(),
                ]),
        ];
    }

    /** @return array{online: string, cash: string, unclassified: string, total: string} */
    private function breakdown(int $online, int $cash, int $unclassified = 0): array
    {
        return [
            'online' => Money::fromMinor($online),
            'cash' => Money::fromMinor($cash),
            'unclassified' => Money::fromMinor($unclassified),
            'total' => Money::fromMinor($online + $cash + $unclassified),
        ];
    }

    /** @return Collection<int, Payment> */
    private function payments(Hotel $hotel, int $outletId, string $from, string $to)
    {
        $timezone = $hotel->timezone ?: config('app.timezone');
        $cutoff = substr((string) ($hotel->business_day_starts_at ?: '05:00:00'), 0, 8);
        $start = CarbonImmutable::parse($from.' '.$cutoff, $timezone)->utc();
        $end = CarbonImmutable::parse($to.' '.$cutoff, $timezone)->addDay()->utc();

        return Payment::query()
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('invoices.hotel_id', $hotel->id)
            ->where('invoices.outlet_id', $outletId)
            ->where('invoices.status', InvoiceStatus::Issued->value)
            ->whereIn('payments.type', [PaymentType::Payment->value, PaymentType::Refund->value])
            ->where('payments.paid_at', '>=', $start)
            ->where('payments.paid_at', '<', $end)
            ->get(['payments.id', 'payments.method', 'payments.amount', 'payments.paid_at']);
    }
}
