<?php

return [
    'freshness_seconds' => max(1, (int) env('PAPER_QUOTE_FRESHNESS_SECONDS', 15)),
];
