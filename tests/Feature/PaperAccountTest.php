<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class PaperAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_read_or_change_trading_data(): void
    {
        $this->get('/')->assertRedirect('/login');

        foreach ([
            '/api/contracts',
            '/api/market/TX-2026-12',
            '/api/account',
            '/api/commands/0a83c38e-324e-4dc0-a95a-bd65ba8c02fe',
        ] as $endpoint) {
            $this->get($endpoint)->assertUnauthorized()->assertJsonPath('message', '請先登入模擬交易帳戶。');
        }

        $this->postJson('/api/orders')->assertUnauthorized();
        $this->postJson('/api/orders/1/cancel')->assertUnauthorized();
    }

    public function test_command_creates_the_account_and_login_and_logout_control_access(): void
    {
        $this->artisan('paper:account', ['email' => 'TRADER@example.test', '--name' => '測試交易者'])
            ->expectsQuestion('輸入密碼（至少 12 字元）', 'test-paper-password')
            ->expectsQuestion('再次輸入密碼', 'test-paper-password')
            ->assertSuccessful();

        $account = User::sole();
        $this->assertSame('trader@example.test', $account->email);
        $this->assertTrue(Hash::check('test-paper-password', $account->password));
        $this->artisan('paper:account', ['email' => 'other@example.test'])->assertFailed();

        $this->from('/login')->post('/login', [
            'email' => 'trader@example.test',
            'password' => 'bad-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', [
            'email' => 'TRADER@example.test',
            'password' => 'test-paper-password',
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($account);
        $this->getJson('/api/account')->assertOk();

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->getJson('/api/account')->assertUnauthorized();
    }
}
