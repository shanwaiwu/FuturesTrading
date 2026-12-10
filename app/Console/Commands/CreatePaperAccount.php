<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class CreatePaperAccount extends Command
{
    protected $signature = 'paper:account {email : 登入用電子郵件} {--name= : 顯示名稱}';

    protected $description = '建立模擬交易帳戶';

    public function handle(): int
    {
        $email = Str::lower(trim($this->argument('email')));
        $name = trim($this->option('name') ?? '模擬交易者');
        $validator = Validator::make(compact('email', 'name'), [
            'email' => ['required', 'email', 'max:254'],
            'name' => ['required', 'string', 'max:80'],
        ]);

        if ($validator->fails()) {
            $this->error('請提供有效的電子郵件及最多 80 字的顯示名稱。');

            return self::FAILURE;
        }

        if (User::exists()) {
            $this->error('模擬交易帳戶已建立。');

            return self::FAILURE;
        }

        $password = $this->secret('輸入密碼（至少 12 字元）');

        if (! is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            $this->error('密碼至少需要 12 字元，且最多 72 位元組。');

            return self::FAILURE;
        }

        if ($password !== $this->secret('再次輸入密碼')) {
            $this->error('兩次輸入的密碼不同。');

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($name, $email, $password): bool {
            if (User::exists()) {
                return false;
            }

            User::create(compact('name', 'email', 'password'));

            return true;
        });

        if (! $created) {
            $this->error('模擬交易帳戶已建立。');

            return self::FAILURE;
        }

        $this->info('已建立模擬交易帳戶。');

        return self::SUCCESS;
    }
}
