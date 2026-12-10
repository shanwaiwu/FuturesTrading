<?php

namespace Tests\Feature;

use App\Models\User;
use App\PaperMarket\Market;
use App\PaperMarket\MarketFixtures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaperMarketTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_contract_list_follows_listing_and_last_trading_times(): void
    {
        app(MarketFixtures::class)->load();
        $this->actingAs(User::factory()->create());

        $this->travelTo($this->taipei('2026-11-19 08:44:59'));
        $this->getJson('/api/contracts')
            ->assertOk()
            ->assertJsonCount(1, 'contracts')
            ->assertJsonPath('contracts.0.id', 'TX-2026-12');

        $this->travelTo($this->taipei('2026-12-16 13:29:59'));
        $this->getJson('/api/contracts')
            ->assertOk()
            ->assertJsonCount(2, 'contracts')
            ->assertJsonPath('contracts.0.expiry_month', '2026-12')
            ->assertJsonPath('contracts.0.tick_size', 1)
            ->assertJsonPath('contracts.0.expires_at', '2026-12-16T13:30:00+08:00')
            ->assertJsonPath('contracts.1.expiry_month', '2027-01')
            ->assertJsonPath('session.kind', 'day');

        $this->travelTo($this->taipei('2026-12-16 13:30:00'));
        $this->getJson('/api/contracts')
            ->assertOk()
            ->assertJsonCount(1, 'contracts')
            ->assertJsonPath('contracts.0.id', 'TX-2027-01')
            ->assertJsonPath('session.kind', 'day');

        $this->getJson('/api/market/TX-2026-12')
            ->assertOk()
            ->assertJsonPath('contract.id', 'TX-2026-12');
    }

    public function test_day_night_and_closed_boundaries_use_the_simulated_calendar(): void
    {
        app(MarketFixtures::class)->load();
        $this->actingAs(User::factory()->create());
        $checks = [
            ['2026-12-15 08:44:59', null, null],
            ['2026-12-15 08:45:00', 'day', '2026-12-15'],
            ['2026-12-15 13:44:59', 'day', '2026-12-15'],
            ['2026-12-15 13:45:00', null, null],
            ['2026-12-15 14:59:59', null, null],
            ['2026-12-15 15:00:00', 'night', '2026-12-16'],
            ['2026-12-15 23:59:59', 'night', '2026-12-16'],
            ['2026-12-16 00:00:00', 'night', '2026-12-16'],
            ['2026-12-16 04:59:59', 'night', '2026-12-16'],
            ['2026-12-16 05:00:00', null, null],
            ['2026-12-17 10:00:00', null, null],
        ];

        foreach ($checks as [$timestamp, $kind, $tradingDate]) {
            $time = $this->taipei($timestamp);
            $this->travelTo($time);
            $response = $this->getJson('/api/contracts')
                ->assertOk()
                ->assertJsonPath('server_time', $time->toIso8601String());

            if ($kind === null) {
                $response->assertJsonPath('session', null);
            } else {
                $response->assertJsonPath('session.kind', $kind)
                    ->assertJsonPath('session.trading_date', $tradingDate)
                    ->assertJsonPath('session.id', "{$tradingDate}-{$kind}");
            }
        }
    }

    public function test_replay_preserves_the_last_quote_and_recovers_months_independently(): void
    {
        config(['paper_market.freshness_seconds' => 15]);
        $this->actingAs(User::factory()->create());
        $primary = '/api/market/TX-2026-12';
        $secondary = '/api/market/TX-2027-01';

        $this->artisan('paper:replay', ['step' => 'waiting'])->assertSuccessful();
        $this->getJson($primary)->assertOk()->assertJsonPath('status', 'waiting')->assertJsonPath('quote', null);

        $this->artisan('paper:replay')->assertSuccessful();
        $first = $this->getJson($primary)
            ->assertOk()
            ->assertJsonPath('status', 'live')
            ->assertJsonPath('quote.last_price', 22000)
            ->assertJsonPath('quote.quoted_at', '2026-12-15T09:00:00+08:00')
            ->assertJsonCount(5, 'quote.bids')
            ->assertJsonCount(5, 'quote.asks')
            ->assertJsonPath('quote.bids.0', ['price' => 21999, 'quantity' => 3])
            ->assertJsonPath('quote.asks.0', ['price' => 22001, 'quantity' => 1])
            ->json('quote');
        $this->getJson($secondary)->assertOk()->assertJsonPath('status', 'waiting')->assertJsonPath('quote', null);

        $this->artisan('paper:replay', ['step' => 'day-next-month'])->assertSuccessful();
        $this->getJson($primary)->assertJsonPath('quote', $first);
        $this->getJson($secondary)
            ->assertJsonPath('status', 'live')
            ->assertJsonPath('quote.last_price', 22100);

        $this->artisan('paper:replay', ['step' => 'day-stale'])->assertSuccessful();
        $this->getJson($primary)->assertJsonPath('status', 'stale')->assertJsonPath('quote', $first);
        $this->getJson($secondary)->assertJsonPath('status', 'stale');

        $this->artisan('paper:replay', ['step' => 'day-disconnected'])->assertSuccessful();
        $this->getJson($primary)->assertJsonPath('status', 'disconnected')->assertJsonPath('quote', $first);
        $this->getJson($secondary)->assertJsonPath('status', 'disconnected');

        $this->artisan('paper:replay', ['step' => 'day-recovered'])->assertSuccessful();
        $this->getJson($primary)
            ->assertJsonPath('status', 'live')
            ->assertJsonPath('quote.last_price', 22003)
            ->assertJsonPath('quote.quoted_at', '2026-12-15T09:00:40+08:00');
        $this->getJson($secondary)
            ->assertJsonPath('status', 'disconnected')
            ->assertJsonPath('quote.last_price', 22100);

        $this->artisan('paper:replay', ['step' => 'day-stale'])->assertFailed();
        $this->artisan('paper:replay', ['step' => 'day-recovered'])->assertSuccessful();
        $this->assertDatabaseCount('paper_quotes', 3);
    }

    public function test_freshness_uses_the_configured_threshold(): void
    {
        config(['paper_market.freshness_seconds' => 4]);
        app(MarketFixtures::class)->load();
        $this->actingAs(User::factory()->create());
        $baseTime = $this->taipei('2026-12-15 09:00:00');
        app(Market::class)->publish('TX-2026-12', $baseTime, 22000, [], []);

        $this->travelTo($baseTime->addSeconds(4));
        $this->getJson('/api/market/TX-2026-12')->assertOk()->assertJsonPath('status', 'live');

        $this->travelTo($baseTime->addSeconds(5));
        $this->getJson('/api/market/TX-2026-12')->assertOk()->assertJsonPath('status', 'stale');
    }

    private function taipei(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, Market::TIMEZONE);
    }
}
