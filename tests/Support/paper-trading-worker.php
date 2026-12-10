<?php

use App\PaperMarket\Market;
use App\PaperTrading\Trading;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $database, $gate, $time, $userId, $command] = $argv;
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $database]);
CarbonImmutable::setTestNow(CarbonImmutable::parse($time));
DB::connection()->getPdo();

echo "ready\n";
fflush(STDOUT);

// 兩個程序共用起跑訊號，以各自的 SQLite 連線競爭同一個寫入鎖。
$deadline = hrtime(true) + 5_000_000_000;
while (!is_file($gate)) {
    if (hrtime(true) >= $deadline) {
        fwrite(STDERR, "等待並行測試訊號逾時。\n");
        exit(1);
    }

    usleep(1_000);
    clearstatcache();
}

[$action, $target, $payload] = json_decode($command, true, flags: JSON_THROW_ON_ERROR);
$trading = $app->make(Trading::class);
$response = match ($action) {
    'submit' => $trading->submit((int) $userId, $payload),
    'cancel' => $trading->cancel((int) $userId, $target, $payload),
    'amend' => $trading->amend((int) $userId, $target, $payload),
    'quote' => $app->make(Market::class)->publish($target, CarbonImmutable::now(), ...$payload)->id,
};
echo json_encode($response, JSON_THROW_ON_ERROR);
