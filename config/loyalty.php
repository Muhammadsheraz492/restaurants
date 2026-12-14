<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Earning
    |--------------------------------------------------------------------------
    | Points are INTEGERS — a customer never holds half a point. Earning is
    | expressed as "one point per this many paisa of net spend", so the default
    | below means 1 point per Rs 100. Earning is calculated on the net amount
    | (before tax) so a tax change never quietly alters the loyalty scheme.
    */
    'earn_per_paisa' => (int) env('LOYALTY_EARN_PER_PAISA', 10000),

    /*
    |--------------------------------------------------------------------------
    | Redemption
    |--------------------------------------------------------------------------
    | What one point is worth when redeemed, in paisa (default: 1 point = Rs 1),
    | and the smallest number of points that may be redeemed at once.
    */
    'point_value_paisa' => (int) env('LOYALTY_POINT_VALUE', 100),
    'min_redeem_points' => (int) env('LOYALTY_MIN_REDEEM', 50),

    /*
    |--------------------------------------------------------------------------
    | Expiry
    |--------------------------------------------------------------------------
    | How long earned points last. 0 disables expiry. `loyalty:expire` runs
    | daily and writes an `expire` row for anything past its date.
    */
    'expiry_months' => (int) env('LOYALTY_EXPIRY_MONTHS', 12),
];
