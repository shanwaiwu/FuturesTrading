<?php

namespace App\PaperTrading;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

class OrderBook
{
    public const ACTIVE_STATUSES = ['accepted', 'partially_filled'];

    public function order(int $orderId): ?array
    {
        $order = $this->orders()->where('paper_orders.id', $orderId)->first();

        return $order === null ? null : $this->formatOrder($order);
    }

    public function account(int $userId): array
    {
        $orders = $this->orders()
            ->where('paper_orders.user_id', $userId)
            ->orderByDesc('paper_orders.id')
            ->get()
            ->map($this->formatOrder(...));

        $fills = DB::table('paper_fills')
            ->join('paper_orders', 'paper_orders.id', '=', 'paper_fills.order_id')
            ->join('paper_contracts', 'paper_contracts.id', '=', 'paper_orders.contract_id')
            ->where('paper_orders.user_id', $userId)
            ->orderByDesc('paper_fills.id')
            ->get([
                'paper_fills.id', 'paper_fills.order_id', 'paper_orders.contract_id', 'paper_contracts.expiry_month',
                'paper_fills.side', 'paper_orders.effect', 'paper_fills.price', 'paper_fills.quantity',
                'paper_orders.trading_date', 'paper_orders.session', 'paper_fills.created_at',
            ])
            ->map(fn (object $fill) => [
                ...(array) $fill,
                'created_at' => $this->timestamp($fill->created_at),
            ]);

        $reservations = $this->closeOrders($userId)
            ->selectRaw('contract_id, side, SUM(remaining_quantity) AS quantity')
            ->groupBy('contract_id', 'side')
            ->get()
            ->keyBy(fn (object $order) => $order->contract_id.':'.self::direction($order->side, 'close'));

        $positions = DB::table('paper_positions')
            ->join('paper_contracts', 'paper_contracts.id', '=', 'paper_positions.contract_id')
            ->where('paper_positions.user_id', $userId)
            ->where('paper_positions.quantity', '>', 0)
            ->orderBy('paper_contracts.expiry_month')
            ->orderBy('paper_positions.direction')
            ->get(['contract_id', 'expiry_month', 'direction', 'quantity'])
            ->map(function (object $position) use ($reservations) {
                $reserved = $reservations->get($position->contract_id.':'.$position->direction)?->quantity ?? 0;

                return [
                    ...(array) $position,
                    'reserved_quantity' => $reserved,
                    'available_quantity' => $position->quantity - $reserved,
                ];
            });

        return ['orders' => $orders->all(), 'fills' => $fills->all(), 'positions' => $positions->all()];
    }

    public function availableToClose(int $userId, string $contractId, string $side): int
    {
        $quantity = $this->position($userId, $contractId, self::direction($side, 'close'))->value('quantity') ?? 0;
        $reserved = $this->closeOrders($userId)->where([
            'contract_id' => $contractId,
            'side' => $side,
        ])->sum('remaining_quantity');

        return $quantity - $reserved;
    }

    public function applyFill(object $order, int $quantity): void
    {
        $direction = self::direction($order->side, $order->effect);
        $position = $this->position($order->user_id, $order->contract_id, $direction);

        if ($order->effect === 'open') {
            DB::table('paper_positions')->insertOrIgnore([
                'user_id' => $order->user_id,
                'contract_id' => $order->contract_id,
                'direction' => $direction,
                'quantity' => 0,
            ]);
            $position->increment('quantity', $quantity);

            return;
        }

        if ($position->where('quantity', '>=', $quantity)->decrement('quantity', $quantity) !== 1) {
            throw new LogicException('成交口數超過可用持倉。');
        }
    }

    public function cancel(object $order): void
    {
        DB::table('paper_orders')->where('id', $order->id)->update([
            'status' => 'cancelled',
            'remaining_quantity' => 0,
            'cancelled_quantity' => $order->cancelled_quantity + $order->remaining_quantity,
            'version' => DB::raw('version + 1'),
        ]);
    }

    // 呼叫端已取得 SQLite 寫入鎖。
    public function nextQueueSequence(): int
    {
        $sequence = DB::table('paper_order_sequence')->where('id', 1);
        $sequence->increment('last_sequence');

        return $sequence->value('last_sequence');
    }

    public function reprice(int $orderId, int $price): void
    {
        DB::table('paper_orders')->where('id', $orderId)->update([
            'limit_price' => $price,
            'queue_sequence' => $this->nextQueueSequence(),
            'version' => DB::raw('version + 1'),
        ]);
    }

    private static function direction(string $side, string $effect): string
    {
        return ($side === 'buy') === ($effect === 'open') ? 'long' : 'short';
    }

    private function orders(): Builder
    {
        return DB::table('paper_orders')
            ->join('paper_contracts', 'paper_contracts.id', '=', 'paper_orders.contract_id')
            ->select('paper_orders.*', 'paper_contracts.expiry_month');
    }

    private function closeOrders(int $userId): Builder
    {
        return DB::table('paper_orders')
            ->where('user_id', $userId)
            ->where('effect', 'close')
            ->whereIn('status', self::ACTIVE_STATUSES);
    }

    private function position(int $userId, string $contractId, string $direction): Builder
    {
        return DB::table('paper_positions')->where([
            'user_id' => $userId,
            'contract_id' => $contractId,
            'direction' => $direction,
        ]);
    }

    private function formatOrder(object $order): array
    {
        return [
            'id' => $order->id,
            'contract_id' => $order->contract_id,
            'expiry_month' => $order->expiry_month,
            'side' => $order->side,
            'effect' => $order->effect,
            'type' => $order->type,
            'version' => $order->version,
            'queue_sequence' => $order->queue_sequence,
            'limit_price' => $order->limit_price,
            'quantity' => $order->quantity,
            'filled_quantity' => $order->filled_quantity,
            'remaining_quantity' => $order->remaining_quantity,
            'cancelled_quantity' => $order->cancelled_quantity,
            'expired_quantity' => $order->expired_quantity,
            'status' => $order->status,
            'rejection_reason' => $order->rejection_reason,
            'trading_date' => $order->trading_date,
            'session' => $order->session,
            'can_cancel' => $order->type === 'limit' && in_array($order->status, self::ACTIVE_STATUSES, true),
            'created_at' => $this->timestamp($order->created_at),
            'expires_at' => $order->expires_at === null ? null : $this->timestamp($order->expires_at),
        ];
    }

    private function timestamp(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, 'Asia/Taipei')->toIso8601String();
    }
}
