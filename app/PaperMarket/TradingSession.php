<?php

namespace App\PaperMarket;

use Illuminate\Database\Eloquent\Model;

class TradingSession extends Model
{
    protected $table = 'paper_market_sessions';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'U';

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}
