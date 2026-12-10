<?php

namespace App\PaperTrading;

use App\PaperMarket\Market;
use App\PaperMarket\Quote;
use App\PaperMarket\TradingSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MatchingEngine
{
    public function __construct(
        private readonly Market $market,
        private readonly OrderBook $book,
    ) {}

    // 呼叫端已取得 SQLite 寫入鎖。
    public function expire(CarbonImmutable $now): void
    {
        DB::table('paper_orders')
            ->whereIn('status', OrderBook::ACTIVE_STATUSES)
            ->where('expires_at', '<=', $now->timestamp)
            ->update([
                'status' => 'expired',
                'expired_quantity' => DB::raw('remaining_quantity'),
                'remaining_quantity' => 0,
                'version' => DB::raw('version + 1'),
            ]);
    }

    public function onMarketChanged(string $contractId, CarbonImmutable $now): void
    {
        $this->expire($now);
        $session = $this->market->sessionAt($now);
        $contract = $this->market->contract($contractId);

        if ($session === null || $contract === null || $now->lt($contract->listed_at) || $now->gte($contract->expires_at)) {
            return;
        }

        $quote = $this->quoteForSession($contractId, $session, $now);

        if ($quote?->status !== 'live') {
            return;
        }

        $this->matchSession($quote, $session, $now);
    }

    public function matchSession(Quote $quote, TradingSession $session, CarbonImmutable $now): void
    {
        $orders = DB::table('paper_orders')
            ->where([
                'contract_id' => $quote->contract_id,
                'session_id' => $session->id,
                'type' => 'limit',
            ])
            ->whereIn('status', OrderBook::ACTIVE_STATUSES)
            ->orderBy('side')
            ->orderByRaw("CASE WHEN side = 'buy' THEN -limit_price ELSE limit_price END")
            ->orderBy('queue_sequence')
            ->get();

        $this->match($orders, $quote, $now);
    }

    public function quoteForSession(string $contractId, TradingSession $session, CarbonImmutable $now): ?Quote
    {
        $quote = $this->market->quote($contractId, $now);

        if ($quote?->status === 'live' && $quote->quoted_at->lt($session->starts_at)) {
            $quote->status = 'stale';
        }

        return $quote;
    }

    public function match(iterable $orders, Quote $quote, CarbonImmutable $now): void
    {
        // 以已寫入的成交還原這個快照的可用價量，重啟後也不會重複提供額度。
        $used = [];
        foreach (DB::table('paper_fills')->where('quote_id', $quote->id)
            ->selectRaw('side, price, SUM(quantity) AS quantity')->groupBy('side', 'price')->get() as $fill) {
            $used[$fill->side][$fill->price] = $fill->quantity;
        }

        $levels = ['buy' => $quote->asks, 'sell' => $quote->bids];
        foreach ($orders as $order) {
            $remaining = $order->remaining_quantity;
            foreach ($levels[$order->side] as ['price' => $price, 'quantity' => $size]) {
                if ($remaining === 0 || !$this->meetsPrice($order, $price)) {
                    break;
                }

                $usedQuantity = $used[$order->side][$price] ?? 0;
                $fillQuantity = min($remaining, $size - $usedQuantity);

                if ($fillQuantity <= 0) {
                    continue;
                }

                $this->recordFill($order, $quote, $price, $fillQuantity, $now);
                $remaining -= $fillQuantity;
                $used[$order->side][$price] = $usedQuantity + $fillQuantity;
            }

            if ($remaining !== $order->remaining_quantity) {
                DB::table('paper_orders')->where('id', $order->id)->update([
                    'status' => $remaining === 0 ? 'filled' : 'partially_filled',
                    'filled_quantity' => $order->filled_quantity + $order->remaining_quantity - $remaining,
                    'remaining_quantity' => $remaining,
                    'version' => DB::raw('version + 1'),
                ]);
            }

            if ($order->type === 'market' && $remaining > 0) {
                $order->remaining_quantity = $remaining;
                $this->book->cancel($order);
            }
        }
    }

    private function meetsPrice(object $order, int $price): bool
    {
        return $order->type === 'market' || ($order->side === 'buy'
            ? $price <= $order->limit_price
            : $price >= $order->limit_price);
    }

    private function recordFill(object $order, Quote $quote, int $price, int $quantity, CarbonImmutable $now): void
    {
        DB::table('paper_fills')->insert([
            'order_id' => $order->id,
            'quote_id' => $quote->id,
            'side' => $order->side,
            'price' => $price,
            'quantity' => $quantity,
            'created_at' => $now->timestamp,
        ]);

        $this->book->applyFill($order, $quantity);
    }
}
