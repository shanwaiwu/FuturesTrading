<?php

namespace App\PaperTrading;

use App\PaperMarket\Contract;
use App\PaperMarket\Market;
use App\PaperMarket\Quote;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Trading
{
    public function __construct(
        private readonly Market $market,
        private readonly MatchingEngine $engine,
        private readonly OrderBook $book,
    ) {}

    public function submit(int $userId, array $payload): array
    {
        return $this->command($userId, 'submit', $payload, function (array $input, CarbonImmutable $now) use ($userId) {
            $error = $this->checkInput($input);

            if ($error !== null) {
                return $this->outcome('rejected', $error);
            }

            $contract = $this->market->contract($input['contract_id']);

            if ($contract === null) {
                return $this->outcome('rejected', '查無此契約，請重新選擇可交易月份。');
            }

            $session = $this->market->sessionAt($now);
            $quote = null;
            $limitPrice = $input['limit_price'] ?? null;

            if ($now->gte($contract->expires_at)) {
                $error = '契約已到期，請重新選擇可交易月份。';
            } elseif (in_array($contract->id, Contract::historyOnlyIds(), true)) {
                $error = '契約僅供查閱歷史 K 線，請重新選擇可交易月份。';
            } elseif ($now->lt($contract->listed_at)) {
                $error = '契約尚未掛牌，請重新選擇可交易月份。';
            } elseif ($session === null) {
                $error = '目前休市，無法接受新委託。';
            } elseif ($limitPrice !== null && $limitPrice % $contract->tick_size !== 0) {
                $error = "限價必須符合 {$contract->tick_size} 點的跳動單位。";
            } elseif (($quote = $this->engine->quoteForSession($contract->id, $session, $now))?->status !== 'live') {
                $error = $this->quoteUnavailable($quote, $contract);
            } elseif ($input['effect'] === 'close'
                && $input['quantity'] > $this->book->availableToClose($userId, $contract->id, $input['side'])) {
                $error = '平倉口數超過扣除掛單保留後的可平倉口數。';
            }

            $orderId = DB::table('paper_orders')->insertGetId([
                'user_id' => $userId,
                'contract_id' => $contract->id,
                'session_id' => $session?->id,
                'trading_date' => $session?->trading_date,
                'session' => $session?->kind,
                'side' => $input['side'],
                'effect' => $input['effect'],
                'type' => $input['type'],
                'limit_price' => $limitPrice,
                'queue_sequence' => $error === null && $input['type'] === 'limit' ? $this->book->nextQueueSequence() : null,
                'quantity' => $input['quantity'],
                'remaining_quantity' => $error === null ? $input['quantity'] : 0,
                'status' => $error === null ? 'accepted' : 'rejected',
                'rejection_reason' => $error,
                'created_at' => $now->timestamp,
                'expires_at' => $error === null ? min($session->ends_at->timestamp, $contract->expires_at->timestamp) : null,
            ]);

            if ($error !== null) {
                return $this->outcome('rejected', $error, $this->book->order($orderId));
            }

            $order = DB::table('paper_orders')->where('id', $orderId)->first();
            $this->engine->match([$order], $quote, $now);

            return $this->outcome('accepted', '已受理委託。', $this->book->order($orderId));
        });
    }

    public function cancel(int $userId, int $orderId, array $payload): array
    {
        return $this->command($userId, 'cancel:'.$orderId, $payload, function (array $input) use ($userId, $orderId) {
            if ($input !== []) {
                return $this->outcome('rejected', '撤單指令內容有誤。');
            }

            $order = DB::table('paper_orders')->where(['user_id' => $userId, 'id' => $orderId])->first();

            if ($order === null) {
                return $this->outcome('rejected', '查無此委託。');
            }

            if ($order->type !== 'limit' || !in_array($order->status, OrderBook::ACTIVE_STATUSES, true)) {
                return $this->outcome('rejected', '這筆委託已無剩餘口數可撤。', $this->book->order($orderId));
            }

            $this->book->cancel($order);

            return $this->outcome('accepted', '已撤銷未成交口數。', $this->book->order($orderId));
        });
    }

    public function amend(int $userId, int $orderId, array $payload): array
    {
        return $this->command($userId, 'amend:'.$orderId, $payload, function (array $input, CarbonImmutable $now) use ($userId, $orderId) {
            $order = DB::table('paper_orders')->where(['user_id' => $userId, 'id' => $orderId])->first();
            if ($order === null) {
                return $this->outcome('rejected', '查無此委託。');
            }

            $current = $this->book->order($orderId);
            $limitPrice = $input['limit_price'] ?? null;
            $version = $input['version'] ?? null;
            if (array_diff_key($input, ['limit_price' => true, 'version' => true]) !== []
                || !is_int($version) || $version <= 0 || !is_int($limitPrice) || $limitPrice <= 0) {
                return $this->outcome('rejected', '改價須包含正整數限價及委託版本。', $current);
            }

            $contract = $this->market->contract($order->contract_id);
            if ($order->type !== 'limit') {
                return $this->outcome('rejected', '只有當盤有效的限價委託可以改價。', $current);
            }

            if (!in_array($order->status, OrderBook::ACTIVE_STATUSES, true) || $order->remaining_quantity <= 0) {
                $message = match ($order->status) {
                    'filled' => '這筆委託已全數成交，無法改價。',
                    'cancelled' => '這筆委託已撤銷，無法改價。',
                    'expired' => $now->gte($contract->expires_at)
                        ? '契約已到期，無法改價。'
                        : '委託有效盤別已結束，無法改價。',
                    default => '這筆委託已無可改價口數。',
                };

                return $this->outcome('rejected', $message, $current);
            }

            if ($now->lt($contract->listed_at) || $now->gte($contract->expires_at)) {
                return $this->outcome('rejected', '契約目前無法交易，無法改價。', $current);
            }

            $session = $this->market->sessionAt($now);
            if ($session === null || $session->id !== $order->session_id) {
                return $this->outcome('rejected', '委託有效盤別已結束，無法改價。', $current);
            }

            if ($limitPrice % $contract->tick_size !== 0) {
                return $this->outcome('rejected', "限價必須符合 {$contract->tick_size} 點的跳動單位。", $current);
            }

            $quote = $this->engine->quoteForSession($contract->id, $session, $now);
            if ($quote?->status !== 'live') {
                return $this->outcome('rejected', $this->quoteUnavailable($quote, $contract), $current);
            }

            if ($version !== $order->version) {
                return [
                    ...$this->outcome('rejected', '委託已變更，請核對最新價位及剩餘口數後重新確認。', $current),
                    'code' => 'order_changed',
                ];
            }

            if ($limitPrice === $order->limit_price) {
                return $this->outcome('accepted', '限價相同，維持目前掛單順位。', $current);
            }

            $this->book->reprice($orderId, $limitPrice);
            $this->engine->matchSession($quote, $session, $now);

            return $this->outcome('accepted', '已調整未成交口數的限價。', $this->book->order($orderId));
        });
    }

    public function lookup(int $userId, string $commandId): ?array
    {
        $response = DB::table('paper_commands')->where([
            'user_id' => $userId,
            'command_id' => strtolower($commandId),
        ])->value('response');

        return $response === null ? null : json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    public function account(int $userId): array
    {
        return DB::transaction(function () use ($userId) {
            $this->engine->expire($this->market->now());

            return $this->book->account($userId);
        });
    }

    private function command(int $userId, string $action, array $payload, Closure $execute): array
    {
        $commandId = $payload['command_id'] ?? null;

        if (!is_string($commandId) || !Str::isUuid($commandId)) {
            return [422, $this->outcome('rejected', '指令識別必須是 UUID。')];
        }

        $commandId = strtolower($commandId);
        unset($payload['command_id']);
        $fingerprint = json_encode([$action, $this->canonicalize($payload)], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return DB::transaction(function () use ($userId, $commandId, $fingerprint, $payload, $execute) {
            $key = ['user_id' => $userId, 'command_id' => $commandId];
            $stored = DB::table('paper_commands')->where($key)->first();

            if ($stored !== null) {
                if ($stored->request !== $fingerprint) {
                    return [409, [
                        'command_id' => $commandId,
                        ...$this->outcome('rejected', '此指令識別已用於不同內容。'),
                    ]];
                }

                return [200, json_decode($stored->response, true, flags: JSON_THROW_ON_ERROR)];
            }

            $now = $this->market->now();
            $this->engine->expire($now);
            $response = ['command_id' => $commandId, ...$execute($payload, $now)];
            DB::table('paper_commands')->insert([
                ...$key,
                'request' => $fingerprint,
                'response' => json_encode($response, JSON_THROW_ON_ERROR),
            ]);

            return [200, $response];
        });
    }

    private function checkInput(array $input): ?string
    {
        $expected = array_flip(['contract_id', 'side', 'effect', 'type', 'quantity', 'limit_price']);

        if (array_diff_key($input, $expected) !== []) {
            return '委託含有不支援的欄位。';
        }

        if (!is_string($input['contract_id'] ?? null) || $input['contract_id'] === '') {
            return '請選擇契約月份。';
        }

        if (!in_array($input['side'] ?? null, ['buy', 'sell'], true)) {
            return '請選擇買進或賣出。';
        }

        if (!in_array($input['effect'] ?? null, ['open', 'close'], true)) {
            return '請選擇新倉或平倉。';
        }

        if (!in_array($input['type'] ?? null, ['market', 'limit'], true)) {
            return '請選擇市價或限價。';
        }

        if (!is_int($input['quantity'] ?? null) || $input['quantity'] <= 0) {
            return '口數必須是正整數。';
        }

        $price = $input['limit_price'] ?? null;
        if ($input['type'] === 'limit' && (!is_int($price) || $price <= 0)) {
            return '限價必須是符合跳動單位的正整數點數。';
        }

        if ($input['type'] === 'market' && $price !== null) {
            return '市價委託無須填寫限價。';
        }

        return null;
    }

    private function quoteUnavailable(?Quote $quote, Contract $contract): string
    {
        $status = $quote?->status ?? ($contract->source_connected ? 'waiting' : 'disconnected');

        return match ($status) {
            'stale' => '行情已過期，請等待本盤新報價。',
            'disconnected' => '行情已中斷，請等待報價恢復。',
            default => '目前尚無行情，請等待本盤首筆報價。',
        };
    }

    private function canonicalize(array $payload): array
    {
        if (!array_is_list($payload)) {
            ksort($payload);
        }

        foreach ($payload as &$value) {
            if (is_array($value)) {
                $value = $this->canonicalize($value);
            }
        }

        return $payload;
    }

    private function outcome(string $result, string $message, ?array $order = null): array
    {
        return compact('result', 'message', 'order');
    }
}
