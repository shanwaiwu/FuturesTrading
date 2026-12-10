<?php

namespace App\PaperMarket;

use Illuminate\Database\Eloquent\Model;

class Quote extends Model
{
    protected $table = 'paper_quotes';

    public $timestamps = false;

    protected $dateFormat = 'U';

    protected $fillable = ['contract_id', 'quoted_at', 'last_price', 'bids', 'asks'];

    protected $visible = ['id', 'quoted_at', 'last_price', 'bids', 'asks'];

    protected function casts(): array
    {
        return [
            'quoted_at' => 'immutable_datetime',
            'last_price' => 'integer',
            'bids' => 'array',
            'asks' => 'array',
        ];
    }
}
