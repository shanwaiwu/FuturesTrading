<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\Market;
use App\PaperMarket\MarketFixtures;
use App\PaperTrading\Trading;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PaperTradingPersistenceTest extends TestCase
{
    private const TRADE_TIME = '2026-12-15T09:00:00+08:00';

    private string $directory;

    private string $database;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/paper-trading-'.Str::uuid();
        File::makeDirectory($this->directory, 0700);
        $this->database = $this->directory.'/trading.sqlite';
        touch($this->database);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->database]);
        DB::purge('sqlite');

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        app(MarketFixtures::class)->load();
        $this->travelTo(CarbonImmutable::parse(self::TRADE_TIME));
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->quote('TX-2026-12', 3);
        $this->quote('TX-2027-01', 3);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            DB::purge('sqlite');
            File::deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function test_records_survive_reopening_real_sqlite_and_expiry_precedes_recovered_quotes(): void
    {
        $december = $this->payload();
        $january = $this->payload(['contract_id' => 'TX-2027-01', 'quantity' => 2]);
        $openLimit = $this->payload(['type' => 'limit', 'limit_price' => 100, 'quantity' => 2]);
        $first = $this->postJson('/api/orders', $december)->assertOk()->json();
        $this->postJson('/api/orders', $january)->assertJsonPath('order.status', 'filled');
        $pending = $this->postJson('/api/orders', $openLimit)->assertJsonPath('order.status', 'accepted')->json('order.id');
        $before = $this->getJson('/api/account')
            ->assertJsonCount(3, 'orders')
            ->assertJsonCount(2, 'fills')
            ->assertJsonCount(2, 'positions')
            ->assertJsonPath('positions.0.expiry_month', '2026-12')
            ->assertJsonPath('positions.0.quantity', 1)
            ->assertJsonPath('positions.1.expiry_month', '2027-01')
            ->assertJsonPath('positions.1.quantity', 2)
            ->json();
        DB::purge('sqlite');

        $this->getJson('/api/account')->assertExactJson($before);
        $this->getJson('/api/commands/'.$december['command_id'])->assertExactJson($first);
        DB::purge('sqlite');

        $this->travelTo(CarbonImmutable::parse('2026-12-15T15:00:00+08:00'));
        $this->quote('TX-2026-12', 3, 90);
        $this->assertDatabaseHas('paper_orders', ['id' => $pending, 'status' => 'expired', 'expired_quantity' => 2]);
        $this->getJson('/api/account')->assertJsonCount(2, 'fills');
    }

    public function test_independent_sqlite_clients_share_the_result_of_concurrent_identical_commands(): void
    {
        $payload = $this->payload();
        [$first, $second] = $this->submitConcurrently($payload, $payload);
        $this->assertSame(200, $first[0]);
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('paper_commands', 1);
        $this->assertDatabaseCount('paper_orders', 1);
        $this->assertDatabaseCount('paper_fills', 1);
    }

    public function test_independent_sqlite_clients_cannot_reserve_more_than_the_available_position(): void
    {
        $this->postJson('/api/orders', $this->payload(['quantity' => 3]))
            ->assertJsonPath('order.filled_quantity', 3);
        $closing = ['side' => 'sell', 'effect' => 'close', 'type' => 'limit', 'limit_price' => 30000, 'quantity' => 2];
        $responses = $this->submitConcurrently($this->payload($closing), $this->payload($closing));
        $this->assertEqualsCanonicalizing(['accepted', 'rejected'], array_column(array_column($responses, 1), 'result'));
        $this->getJson('/api/account')
            ->assertJsonPath('positions.0.quantity', 3)
            ->assertJsonPath('positions.0.reserved_quantity', 2)
            ->assertJsonPath('positions.0.available_quantity', 1);
    }

    public function test_existing_sqlite_orders_keep_their_priority_and_share_the_new_sequence_across_processes(): void
    {
        $migration = ['--force' => true, '--path' => ['database/migrations/2026_01_01_000300_add_paper_order_version_and_queue.php']];
        $this->assertSame(0, Artisan::call('migrate:rollback', $migration));
        $market = app(Market::class);
        $session = $market->sessionAt($market->now());
        $legacyFields = [
            'user_id' => $this->user->id,
            'contract_id' => 'TX-2026-12',
            'session_id' => $session->id,
            'trading_date' => $session->trading_date,
            'session' => $session->kind,
            'side' => 'buy',
            'effect' => 'open',
            'type' => 'limit',
            'quantity' => 1,
            'remaining_quantity' => 1,
            'status' => 'accepted',
            'created_at' => $market->now()->timestamp,
            'expires_at' => $session->ends_at->timestamp,
        ];
        foreach ([9 => 19999, 15 => 20000, 28 => 20000] as $id => $price) {
            DB::table('paper_orders')->insert([...$legacyFields, 'id' => $id, 'limit_price' => $price]);
        }
        $legacyPriority = DB::table('paper_orders')->orderByDesc('limit_price')->orderBy('id')->pluck('id')->all();
        DB::purge('sqlite');

        $this->assertSame(0, Artisan::call('migrate', $migration));
        $this->assertSame($legacyPriority, DB::table('paper_orders')->orderByDesc('limit_price')->orderBy('queue_sequence')->pluck('id')->all());
        [$response] = $this->submitConcurrently($this->payload(['type' => 'limit', 'limit_price' => 20000]));
        $newOrder = $response[1]['order'];
        $this->assertGreaterThan(28, $newOrder['queue_sequence']);
        $this->assertSame(1, $newOrder['version']);
        $this->getJson('/api/account')
            ->assertJsonPath('orders.0', $newOrder)
            ->assertJsonPath('orders.1.queue_sequence', 28)
            ->assertJsonPath('orders.1.version', 1);

        $this->quote('TX-2026-12', 1, 19999);
        $this->getJson('/api/account')
            ->assertJsonPath('fills.0.order_id', 15)
            ->assertJsonPath('orders.2.version', 2)
            ->assertJsonPath('orders.2.queue_sequence', 15);
    }

    public function test_independent_clients_validate_ownership_tick_size_and_quote_before_amending(): void
    {
        $order = $this->postJson('/api/orders', $this->payload(['type' => 'limit', 'limit_price' => 19990]))->json('order');
        $otherAccount = User::factory()->create();
        DB::table('paper_contracts')->where('id', $order['contract_id'])->update(['tick_size' => 2]);
        [$foreign, $offTick] = $this->runConcurrently(
            ['amend', $order['id'], $this->amendment($order, 19992), $otherAccount->id],
            ['amend', $order['id'], $this->amendment($order, 19991)],
        );
        $this->assertSame('查無此委託。', $foreign[1]['message']);
        $this->assertNull($foreign[1]['order']);
        $this->assertSame('限價必須符合 2 點的跳動單位。', $offTick[1]['message']);
        $this->assertSame($order, $offTick[1]['order']);

        $this->travelTo(CarbonImmutable::parse(self::TRADE_TIME)->addSeconds(config('paper_market.freshness_seconds') + 1));
        [$expiredQuote] = $this->runConcurrently(['amend', $order['id'], $this->amendment($order, 19992)]);
        $this->assertSame('行情已過期，請等待本盤新報價。', $expiredQuote[1]['message']);
        $this->assertSame($order, $expiredQuote[1]['order']);

        $market = app(Market::class);
        $market->disconnect($order['contract_id'], $market->now());
        [$disconnected] = $this->runConcurrently(['amend', $order['id'], $this->amendment($order, 19992)]);
        $this->assertSame('行情已中斷，請等待報價恢復。', $disconnected[1]['message']);
        $this->getJson('/api/account')->assertJsonPath('orders.0', $order);
    }

    public function test_amendment_after_contract_cutoff_and_session_close_returns_expired_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16T13:29:59+08:00'));
        $this->quote('TX-2026-12', 1);
        $this->quote('TX-2027-01', 1);
        $december = $this->postJson('/api/orders', $this->payload(['type' => 'limit', 'limit_price' => 19990]))->json('order');
        $january = $this->postJson('/api/orders', $this->payload([
            'contract_id' => 'TX-2027-01', 'type' => 'limit', 'limit_price' => 19990,
        ]))->json('order');

        $this->travelTo(CarbonImmutable::parse('2026-12-16T13:30:00+08:00'));
        [$contractExpiry] = $this->runConcurrently(['amend', $december['id'], $this->amendment($december, 19991)]);
        $this->assertSame('契約已到期，無法改價。', $contractExpiry[1]['message']);
        $this->assertSame('expired', $contractExpiry[1]['order']['status']);
        $this->assertSame(2, $contractExpiry[1]['order']['version']);
        $this->assertSame($december['queue_sequence'], $contractExpiry[1]['order']['queue_sequence']);

        $this->travelTo(CarbonImmutable::parse('2026-12-16T13:45:00+08:00'));
        [$sessionClose] = $this->runConcurrently(['amend', $january['id'], $this->amendment($january, 19991)]);
        $this->assertSame('委託有效盤別已結束，無法改價。', $sessionClose[1]['message']);
        $this->assertSame('expired', $sessionClose[1]['order']['status']);
        $this->assertSame(2, $sessionClose[1]['order']['version']);
        $this->assertSame(1, $sessionClose[1]['order']['expired_quantity']);
    }

    public function test_previous_confirmation_stays_stale_after_repricing_back_and_after_partial_or_full_fill(): void
    {
        $order = $this->postJson('/api/orders', $this->payload([
            'type' => 'limit', 'limit_price' => 19999, 'quantity' => 2,
        ]))->json('order');
        [$away] = $this->runConcurrently(['amend', $order['id'], $this->amendment($order, 19998)]);
        [$back] = $this->runConcurrently(['amend', $order['id'], $this->amendment($away[1]['order'], 19999)]);
        $restoredPrice = $back[1]['order'];
        $this->assertSame($order['limit_price'], $restoredPrice['limit_price']);
        $this->assertSame($order['version'] + 2, $restoredPrice['version']);

        $url = '/api/orders/'.$order['id'].'/amend';
        $this->postJson($url, $this->amendment($order, 19997))
            ->assertJsonPath('code', 'order_changed')
            ->assertJsonPath('order', $restoredPrice);

        $this->quote($order['contract_id'], 1, 19998);
        [$partial] = $this->runConcurrently(['amend', $order['id'], $this->amendment($restoredPrice, 19997)]);
        $this->assertSame('order_changed', $partial[1]['code']);
        $this->assertSame(1, $partial[1]['order']['remaining_quantity']);
        $this->assertSame(1, $partial[1]['order']['filled_quantity']);
        $this->assertSame($restoredPrice['version'] + 1, $partial[1]['order']['version']);

        $this->quote($order['contract_id'], 1, 19998);
        [$filled] = $this->runConcurrently(['amend', $order['id'], $this->amendment($partial[1]['order'], 19997)]);
        $this->assertSame('這筆委託已全數成交，無法改價。', $filled[1]['message']);
        $this->assertSame('filled', $filled[1]['order']['status']);
        $this->assertSame(0, $filled[1]['order']['remaining_quantity']);
        $this->getJson('/api/account')->assertJsonCount(2, 'fills');
    }

    public function test_independent_clients_share_the_result_of_retried_amendment_with_one_queue_change_and_fill(): void
    {
        $order = $this->postJson('/api/orders', $this->payload([
            'type' => 'limit', 'limit_price' => 19999, 'quantity' => 4,
        ]))->json('order');
        $payload = $this->amendment($order, 20001);
        $command = ['amend', $order['id'], $payload];
        [$first, $second] = $this->runConcurrently($command, $command);
        $this->assertSame(200, $first[0]);
        $this->assertSame($first, $second);
        $this->assertSame('accepted', $first[1]['result']);
        $this->assertSame($order['queue_sequence'] + 1, $first[1]['order']['queue_sequence']);
        $this->assertSame($order['version'] + 2, $first[1]['order']['version']);
        $this->assertSame(3, $first[1]['order']['filled_quantity']);
        $this->assertDatabaseCount('paper_commands', 2);
        $this->assertDatabaseCount('paper_fills', 1);

        $url = '/api/orders/'.$order['id'].'/amend';
        $this->getJson('/api/commands/'.$payload['command_id'])->assertExactJson($first[1]);
        $this->postJson($url, [...$payload, 'limit_price' => 20002])->assertConflict();
        $this->postJson($url, [...$payload, 'version' => $first[1]['order']['version']])->assertConflict();
        $this->getJson('/api/account')->assertJsonPath('orders.0', $first[1]['order']);
    }

    public function test_cancel_and_marketable_amendment_race_for_the_same_remaining_quantity(): void
    {
        $order = $this->postJson('/api/orders', $this->payload(['type' => 'limit', 'limit_price' => 19999]))->json('order');
        [$amend, $cancel] = $this->runConcurrently(
            ['amend', $order['id'], $this->amendment($order, 20001)],
            ['cancel', $order['id'], ['command_id' => (string) Str::uuid()]],
        );
        $this->assertEqualsCanonicalizing(['accepted', 'rejected'], [$amend[1]['result'], $cancel[1]['result']]);

        $amendWon = $amend[1]['result'] === 'accepted';
        $result = $amendWon ? 'filled' : 'cancelled';
        $this->assertSame($result, $amend[1]['order']['status']);
        $this->assertSame($amend[1]['order'], $cancel[1]['order']);
        $this->getJson('/api/account')
            ->assertJsonCount($amendWon ? 1 : 0, 'fills')
            ->assertJsonPath('orders.0.status', $result)
            ->assertJsonPath('orders.0.remaining_quantity', 0)
            ->assertJsonPath('orders.0.version', $amendWon ? 3 : 2);
    }

    public function test_new_quote_and_amendment_serialize_when_the_quote_can_fill_at_the_original_price(): void
    {
        $contractId = 'TX-2026-12';
        foreach ([1, 2] as $size) {
            $this->quote($contractId, 1);
            $order = $this->postJson('/api/orders', $this->payload([
                'type' => 'limit', 'limit_price' => 19999, 'quantity' => $size,
            ]))->json('order');
            [$amend, $quoteId] = $this->runConcurrently(
                ['amend', $order['id'], $this->amendment($order, 19998)],
                ['quote', $contractId, $this->depth(19998, 1)],
            );
            $amendWon = $amend[1]['result'] === 'accepted';
            $this->getJson('/api/account')
                ->assertJsonPath('orders.0.version', $order['version'] + 1)
                ->assertJsonPath('orders.0.limit_price', $amendWon ? 19998 : 19999)
                ->assertJsonPath('orders.0.remaining_quantity', $amendWon ? $size : $size - 1);

            $fills = DB::table('paper_fills')->where(['quote_id' => $quoteId, 'order_id' => $order['id']])->get();
            $this->assertCount($amendWon ? 0 : 1, $fills);
            if (!$amendWon) {
                $this->assertSame(19999, $fills->first()->price);
                if ($size === 2) {
                    $this->assertSame('order_changed', $amend[1]['code']);
                } else {
                    $this->assertSame('filled', $amend[1]['order']['status']);
                }
            }
        }
    }

    private function amendment(array $order, int $price): array
    {
        return [
            'command_id' => (string) Str::uuid(),
            'limit_price' => $price,
            'version' => $order['version'],
        ];
    }

    private function submitConcurrently(array ...$payloads): array
    {
        return $this->runConcurrently(...array_map(fn (array $payload) => ['submit', null, $payload], $payloads));
    }

    private function runConcurrently(array ...$commands): array
    {
        $gate = $this->directory.'/gate-'.Str::uuid();
        $time = app(Market::class)->now()->toIso8601String();
        $workers = array_map(fn (array $command) => new Process([
            PHP_BINARY,
            base_path('tests/Support/paper-trading-worker.php'),
            $this->database,
            $gate,
            $time,
            (string) ($command[3] ?? $this->user->id),
            json_encode(array_slice($command, 0, 3), JSON_THROW_ON_ERROR),
        ], base_path(), timeout: 10), $commands);

        try {
            foreach ($workers as $worker) {
                $worker->start();
            }

            $deadline = hrtime(true) + 5_000_000_000;
            foreach ($workers as $worker) {
                while ($worker->isRunning() && !str_contains($worker->getOutput(), "ready\n") && hrtime(true) < $deadline) {
                    usleep(1_000);
                }
                $this->assertStringContainsString("ready\n", $worker->getOutput(), $worker->getErrorOutput());
            }

            // 保持另一個寫入交易，確保兩個獨立請求發出時必須等待 SQLite 寫入鎖。
            DB::beginTransaction();
            try {
                touch($gate);
                usleep(100_000);
                foreach ($workers as $worker) {
                    $this->assertTrue($worker->isRunning(), $worker->getOutput().$worker->getErrorOutput());
                }
            } finally {
                DB::rollBack();
            }

            return array_map(function (Process $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
                $response = substr($worker->getOutput(), strlen("ready\n"));

                return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
            }, $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    private function payload(array $overrides = []): array
    {
        return [
            'command_id' => (string) Str::uuid(),
            'contract_id' => 'TX-2026-12',
            'side' => 'buy',
            'effect' => 'open',
            'type' => 'market',
            'quantity' => 1,
            ...$overrides,
        ];
    }

    private function quote(string $contractId, int $askSize, int $mid = 20000): void
    {
        $market = app(Market::class);
        $market->publish($contractId, $market->now(), ...$this->depth($mid, $askSize));
    }

    private function depth(int $mid, int $askSize): array
    {
        return [
            'lastPrice' => $mid,
            'bids' => array_map(fn (int $level) => ['price' => $mid - $level, 'quantity' => 1], range(1, 5)),
            'asks' => array_map(fn (int $level) => ['price' => $mid + $level, 'quantity' => $level === 1 ? $askSize : 0], range(1, 5)),
        ];
    }
}
