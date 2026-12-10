<?php

namespace App\PaperMarket;

use Illuminate\Database\Eloquent\Model;

class Contract extends Model
{
    protected $table = 'paper_contracts';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $dateFormat = 'U';

    protected $hidden = ['source_connected'];

    public static function historyOnlyIds(): array
    {
        return array_column(MarketFixtures::taifexHistoryContracts(), 'id');
    }

    protected function casts(): array
    {
        return [
            'tick_size' => 'integer',
            'listed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'source_connected' => 'boolean',
        ];
    }
}
