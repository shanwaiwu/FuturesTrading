<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\Market;
use App\PaperMarket\MarketFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PaperTradingTest extends TestCase
{
    use RefreshDatabase;

    private const DECEMBER = 'TX-2026-12';

    private const JANUARY = 'TX-2027-01';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        app(MarketFixtures::class)->load();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        config(['paper_market.freshness_seconds' => 10]);
        $this->moveClock('2026-12-15 09:00:00');
    }

    public function test_new_order_validates_the_calendar_quote_tick_size_and_quantity(): void
    {
        $this->submit()->assertJsonPath('message', '目前尚無行情，請等待本盤首筆報價。');
        $this->quote();
        $this->submit(['quantity' => 0])
            ->assertJsonPath('result', 'rejected')
            ->assertJsonPath('message', '口數必須是正整數。');
        $this->submit(['quantity' => 1.5])->assertJsonPath('message', '口數必須是正整數。');
        $this->submit(['type' => 'limit', 'limit_price' => 20000.5])
            ->assertJsonPath('message', '限價必須是符合跳動單位的正整數點數。');

        DB::table('paper_contracts')->where('id', self::DECEMBER)->update(['tick_size' => 2]);
        $this->submit(['type' => 'limit', 'limit_price' => 20001])
            ->assertJsonPath('message', '限價必須符合 2 點的跳動單位。')
            ->assertJsonPath('order.status', 'rejected');

        $this->moveClock('2026-12-15 09:00:11');
        $this->submit()->assertJsonPath('message', '行情已過期，請等待本盤新報價。');

        $this->moveClock('2026-12-15 13:45:00');
        $this->submit()->assertJsonPath('message', '目前休市，無法接受新委託。');

        $this->moveClock('2026-12-16 13:30:00');
        $this->quote();
        $this->submit()->assertJsonPath('message', '契約已到期，請重新選擇可交易月份。');

        $this->getJson('/api/account')->assertOk()->assertJsonPath('fills', [])->assertJsonPath('positions', []);
    }

    public function test_commands_can_be_looked_up_and_same_identifier_cannot_change_contents(): void
    {
        $this->quote(askSize: 5);
        $commandId = (string) Str::uuid();

        $this->getJson('/api/commands/'.$commandId)->assertNotFound();
        $this->postJson('/api/orders/999999999999999999999999/cancel', ['command_id' => $commandId])->assertNotFound();
        $original = $this->submit(['command_id' => $commandId])->json();
        $this->submit(['command_id' => $commandId])->assertExactJson($original);
        $this->getJson('/api/commands/'.$commandId)->assertOk()->assertExactJson($original);
        $this->postJson('/api/orders/'.$original['order']['id'].'/cancel', ['command_id' => $commandId])->assertConflict();
        $this->submit(['command_id' => $commandId, 'quantity' => 2])
            ->assertConflict()
            ->assertJsonPath('message', '此指令識別已用於不同內容。');
        $this->getJson('/api/account')->assertJsonCount(1, 'orders')->assertJsonCount(1, 'fills');
    }

    public function test_market_ioc_cancels_unfilled_quantity_and_reuses_no_consumed_depth(): void
    {
        $this->quote(askSize: 1);
        $this->submit(['quantity' => 3])
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.filled_quantity', 1)
            ->assertJsonPath('order.cancelled_quantity', 2)
            ->assertJsonPath('order.remaining_quantity', 0);
        $this->submit()
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.filled_quantity', 0);
        $this->getJson('/api/account')
            ->assertJsonCount(1, 'fills')
            ->assertJsonPath('fills.0.price', 20001)
            ->assertJsonPath('positions.0.quantity', 1);
    }

    public function test_limit_orders_match_best_eligible_prices_for_each_side(): void
    {
        $this->quote(askSize: 1, bidSize: 2, outerAskSize: 3, outerBidSize: 3);
        $this->submit(['type' => 'limit', 'limit_price' => 20001, 'quantity' => 3])
            ->assertJsonPath('order.status', 'partially_filled')
            ->assertJsonPath('order.filled_quantity', 1);
        $this->submit(['side' => 'sell', 'type' => 'limit', 'limit_price' => 19999, 'quantity' => 3])
            ->assertJsonPath('order.status', 'partially_filled')
            ->assertJsonPath('order.filled_quantity', 2);

        $this->getJson('/api/account')
            ->assertJsonCount(2, 'fills')
            ->assertJsonPath('fills.0.price', 19999)
            ->assertJsonPath('fills.1.price', 20001);
    }

    public function test_matching_uses_price_then_acceptance_priority_and_resumes_on_new_quotes(): void
    {
        $this->quote();
        $firstLowerPrice = $this->submit(['type' => 'limit', 'limit_price' => 19999])->json('order.id');
        $firstAtBestPrice = $this->submit(['type' => 'limit', 'limit_price' => 20000])->json('order.id');
        $secondAtBestPrice = $this->submit(['type' => 'limit', 'limit_price' => 20000])->json('order.id');

        app(Market::class)->disconnect(self::DECEMBER, app(Market::class)->now());
        $this->getJson('/api/account')
            ->assertJsonCount(0, 'fills')
            ->assertJsonPath('orders.0.status', 'accepted');
        $this->submit()->assertJsonPath('order.status', 'rejected')
            ->assertJsonPath('message', '行情已中斷，請等待報價恢復。');

        $this->moveClock('2026-12-15 09:00:01');
        $this->quote(askSize: 1, mid: 19998);
        $this->getJson('/api/account')->assertJsonCount(1, 'fills')->assertJsonPath('fills.0.order_id', $firstAtBestPrice);
        $this->moveClock('2026-12-15 09:00:02');
        $this->quote(askSize: 1, mid: 19998);
        $this->getJson('/api/account')->assertJsonCount(2, 'fills')->assertJsonPath('fills.0.order_id', $secondAtBestPrice);
        $this->assertDatabaseHas('paper_orders', ['id' => $firstLowerPrice, 'status' => 'accepted']);
    }

    public function test_working_orders_expire_at_the_earlier_of_contract_expiry_and_session_close(): void
    {
        $this->moveClock('2026-12-16 13:29:59');
        $this->quote(askSize: 1);
        $this->quote(self::JANUARY, askSize: 1);
        $near = $this->submit(['type' => 'limit', 'limit_price' => 20001, 'quantity' => 2])->json('order.id');
        $far = $this->submit([
            'contract_id' => self::JANUARY,
            'type' => 'limit',
            'limit_price' => 20001,
            'quantity' => 2,
        ])->json('order.id');

        $this->moveClock('2026-12-16 13:30:00');
        $this->quote(askSize: 2);
        $this->assertDatabaseHas('paper_orders', ['id' => $near, 'status' => 'expired', 'filled_quantity' => 1, 'expired_quantity' => 1]);
        $this->assertDatabaseHas('paper_orders', ['id' => $far, 'status' => 'partially_filled', 'filled_quantity' => 1]);

        $this->moveClock('2026-12-16 13:45:00');
        $this->getJson('/api/account')->assertJsonPath('orders.0.status', 'expired')
            ->assertJsonPath('orders.0.expired_quantity', 1)->assertJsonCount(2, 'fills');
        $this->cancel($far)->assertJsonPath('result', 'rejected');
    }

    public function test_buying_to_close_short_and_selling_to_close_long_are_separate_from_opening(): void
    {
        $this->quote(askSize: 10, bidSize: 10);
        $this->submit(['quantity' => 3])->assertJsonPath('order.status', 'filled');
        $this->submit(['side' => 'sell', 'quantity' => 4])->assertJsonPath('order.status', 'filled');
        $this->submit(['side' => 'sell', 'effect' => 'close'])->assertJsonPath('order.status', 'filled');
        $this->submit(['effect' => 'close', 'quantity' => 2])->assertJsonPath('order.status', 'filled');

        $this->getJson('/api/account')
            ->assertJsonPath('positions.0.direction', 'long')
            ->assertJsonPath('positions.0.quantity', 2)
            ->assertJsonPath('positions.1.direction', 'short')
            ->assertJsonPath('positions.1.quantity', 2);
    }

    public function test_partial_close_reserves_only_remaining_lots_and_cancel_releases_the_reservation(): void
    {
        $this->quote(askSize: 3, bidSize: 1);
        $this->submit(['quantity' => 3])->assertJsonPath('order.status', 'filled');
        $closing = $this->submit([
            'side' => 'sell', 'effect' => 'close', 'type' => 'limit', 'limit_price' => 19999, 'quantity' => 3,
        ])->assertJsonPath('order.status', 'partially_filled')->json('order.id');

        $this->getJson('/api/account')
            ->assertJsonPath('positions.0.quantity', 2)
            ->assertJsonPath('positions.0.reserved_quantity', 2)
            ->assertJsonPath('positions.0.available_quantity', 0);
        $this->submit(['side' => 'sell', 'effect' => 'close'])->assertJsonPath('result', 'rejected');

        $commandId = (string) Str::uuid();
        $cancelled = $this->cancel($closing, $commandId)
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.filled_quantity', 1)
            ->assertJsonPath('order.cancelled_quantity', 2)
            ->json();
        $this->cancel($closing, $commandId)->assertExactJson($cancelled);
        $this->getJson('/api/account')
            ->assertJsonCount(2, 'fills')
            ->assertJsonPath('positions.0.quantity', 2)
            ->assertJsonPath('positions.0.reserved_quantity', 0)
            ->assertJsonPath('positions.0.available_quantity', 2);
    }

    public function test_amending_partial_order_preserves_fills_and_requeues_behind_existing_orders_at_the_price(): void
    {
        $this->quote(askSize: 1);
        $partiallyFilled = $this->submit(['type' => 'limit', 'limit_price' => 20001, 'quantity' => 3])->json('order');
        $waiting = $this->submit(['type' => 'limit', 'limit_price' => 20000])->json('order');
        $this->assertSame(2, $partiallyFilled['version']);

        $changed = $this->amend($partiallyFilled, 20000)
            ->assertJsonPath('result', 'accepted')
            ->assertJsonPath('order.id', $partiallyFilled['id'])
            ->assertJsonPath('order.expires_at', $partiallyFilled['expires_at'])
            ->assertJsonPath('order.quantity', 3)
            ->assertJsonPath('order.filled_quantity', 1)
            ->assertJsonPath('order.remaining_quantity', 2)
            ->assertJsonPath('order.version', 3)
            ->json('order');
        $this->assertGreaterThan($waiting['queue_sequence'], $changed['queue_sequence']);
        $this->amend($waiting, 20000)->assertJsonPath('result', 'accepted')->assertJsonPath('order', $waiting);

        $this->moveClock('2026-12-15 09:00:01');
        $this->quote(askSize: 1, mid: 19999);
        $this->getJson('/api/account')
            ->assertJsonCount(2, 'fills')
            ->assertJsonPath('fills.0.order_id', $waiting['id'])
            ->assertJsonPath('fills.1.order_id', $partiallyFilled['id'])
            ->assertJsonPath('fills.1.price', 20001)
            ->assertJsonPath('orders.1.remaining_quantity', 2);
    }

    public function test_amending_to_a_marketable_price_matches_only_the_remaining_shared_quote_size(): void
    {
        $this->quote(askSize: 1);
        $partiallyFilled = $this->submit(['type' => 'limit', 'limit_price' => 20001, 'quantity' => 3])->json('order');
        $this->moveClock('2026-12-15 09:00:01');
        $this->quote(askSize: 2, mid: 20001);
        $this->submit()->assertJsonPath('order.filled_quantity', 1);

        $this->amend($partiallyFilled, 20002)
            ->assertJsonPath('result', 'accepted')
            ->assertJsonPath('order.id', $partiallyFilled['id'])
            ->assertJsonPath('order.limit_price', 20002)
            ->assertJsonPath('order.filled_quantity', 2)
            ->assertJsonPath('order.remaining_quantity', 1)
            ->assertJsonPath('order.version', $partiallyFilled['version'] + 2);
        $this->submit()->assertJsonPath('order.filled_quantity', 0);

        $this->getJson('/api/account')
            ->assertJsonCount(3, 'fills')
            ->assertJsonPath('fills.0.order_id', $partiallyFilled['id'])
            ->assertJsonPath('fills.0.price', 20002)
            ->assertJsonPath('fills.0.quantity', 1)
            ->assertJsonPath('fills.2.order_id', $partiallyFilled['id'])
            ->assertJsonPath('fills.2.price', 20001)
            ->assertJsonPath('positions.0.quantity', 3);
    }

    public function test_amending_an_existing_close_order_preserves_its_remaining_reservation(): void
    {
        $this->quote(askSize: 3, bidSize: 1);
        $this->submit(['quantity' => 3])->assertJsonPath('order.status', 'filled');
        $closing = $this->submit([
            'side' => 'sell', 'effect' => 'close', 'type' => 'limit', 'limit_price' => 19999, 'quantity' => 3,
        ])->assertJsonPath('order.status', 'partially_filled')->json('order');

        $this->amend($closing, 20000)->assertJsonPath('result', 'accepted')
            ->assertJsonPath('order.effect', 'close')
            ->assertJsonPath('order.remaining_quantity', 2);
        $this->getJson('/api/account')
            ->assertJsonPath('positions.0.quantity', 2)
            ->assertJsonPath('positions.0.reserved_quantity', 2)
            ->assertJsonPath('positions.0.available_quantity', 0);
        $this->submit(['side' => 'sell', 'effect' => 'close'])->assertJsonPath('result', 'rejected');

        $this->moveClock('2026-12-15 09:00:01');
        $this->quote(bidSize: 1, mid: 20001);
        $this->getJson('/api/account')
            ->assertJsonPath('fills.0.order_id', $closing['id'])
            ->assertJsonPath('fills.0.price', 20000)
            ->assertJsonPath('positions.0.quantity', 1)
            ->assertJsonPath('positions.0.reserved_quantity', 1);
    }

    public function test_filling_first_and_cancelling_first_preserve_only_the_winners_lots(): void
    {
        $this->quote();
        $fillFirst = $this->submit(['type' => 'limit', 'limit_price' => 20001])->json('order.id');
        $cancelFirst = $this->submit(['type' => 'limit', 'limit_price' => 20001])->json('order.id');
        $this->cancel($cancelFirst)->assertJsonPath('order.status', 'cancelled');

        $this->moveClock('2026-12-15 09:00:01');
        $this->quote(askSize: 2);
        $this->cancel($fillFirst)->assertJsonPath('message', '這筆委託已無剩餘口數可撤。')
            ->assertJsonPath('order.status', 'filled');
        $this->getJson('/api/account')->assertJsonCount(1, 'fills')
            ->assertJsonPath('fills.0.order_id', $fillFirst);
    }

    public function test_new_session_reloads_account_data_and_keeps_months_separate(): void
    {
        $this->quote(askSize: 2);
        $this->quote(self::JANUARY, askSize: 3);
        $this->submit(['quantity' => 2]);
        $this->submit(['contract_id' => self::JANUARY, 'quantity' => 3]);
        $initial = $this->getJson('/api/account')
            ->assertJsonPath('positions.0.expiry_month', '2026-12')
            ->assertJsonPath('positions.0.quantity', 2)
            ->assertJsonPath('positions.1.expiry_month', '2027-01')
            ->assertJsonPath('positions.1.quantity', 3)
            ->json();

        Auth::forgetGuards();
        $this->actingAs(User::query()->findOrFail($this->user->id));
        $this->getJson('/api/account')->assertOk()->assertExactJson($initial);
    }

    private function submit(array $changes = []): TestResponse
    {
        return $this->postJson('/api/orders', [
            'command_id' => (string) Str::uuid(),
            'contract_id' => self::DECEMBER,
            'side' => 'buy',
            'effect' => 'open',
            'type' => 'market',
            'quantity' => 1,
            ...$changes,
        ]);
    }

    private function cancel(int $orderId, ?string $commandId = null): TestResponse
    {
        return $this->postJson('/api/orders/'.$orderId.'/cancel', [
            'command_id' => $commandId ?? (string) Str::uuid(),
        ]);
    }

    private function amend(array $order, int $price): TestResponse
    {
        return $this->postJson('/api/orders/'.$order['id'].'/amend', [
            'command_id' => (string) Str::uuid(),
            'limit_price' => $price,
            'version' => $order['version'],
        ]);
    }

    private function moveClock(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, Market::TIMEZONE));
    }

    private function quote(
        string $contractId = self::DECEMBER,
        int $askSize = 0,
        int $bidSize = 0,
        int $mid = 20000,
        int $outerAskSize = 0,
        int $outerBidSize = 0,
    ): void {
        $market = app(Market::class);
        $market->publish(
            $contractId,
            $market->now(),
            $mid,
            array_map(fn (int $level) => ['price' => $mid - $level, 'quantity' => $level === 1 ? $bidSize : $outerBidSize], range(1, 5)),
            array_map(fn (int $level) => ['price' => $mid + $level, 'quantity' => $level === 1 ? $askSize : $outerAskSize], range(1, 5)),
        );
    }
}
