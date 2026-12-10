<?php

return static function (iterable $contracts, iterable $sessions, int $cutoff): iterable {
    foreach ($sessions as $session) {
        foreach ($contracts as $month => $contract) {
            $start = max($session['starts_at'], $contract['listed_at']);
            $end = min($session['ends_at'], $contract['expires_at'], $cutoff);
            $basePrice = 21800 + $month * 100 + intdiv($session['starts_at'], 3600) % 300;

            for ($time = $start + 9; $time < $end; $time += 8 * 60) {
                $offset = $time - $session['starts_at'];
                $price = $basePrice + intdiv($offset, 60) % 53;

                yield [
                    'contract_id' => $contract['id'],
                    'traded_at' => $time,
                    'price' => $price,
                    'source_id' => 'history:'.$session['id'].':'.$offset,
                ];

                if ($time + 17 < $end) {
                    yield [
                        'contract_id' => $contract['id'],
                        'traded_at' => $time + 17,
                        'price' => $price + $offset % 7 - 3,
                        'source_id' => 'history:'.$session['id'].':'.($offset + 17),
                    ];
                }
            }
        }
    }
};
