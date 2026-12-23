<?php

return [
    // A shop can send only what its fund has (App\Services\Shops\FundBook).
    // Off only for tests that are not about the fund.
    'fund_check' => env('SHOP_FUND_CHECK', true),

    // The POS shows the fund yellow below this (৳), red at zero.
    'fund_low' => env('SHOP_FUND_LOW', 5000),
];
