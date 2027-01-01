<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Audit queue connection
    |--------------------------------------------------------------------------
    |
    | The listener writes through this connection. Tests set it to sync so a
    | request stores the row before the response. Production uses the audit
    | database connection defined in config/queue.php.
    |
    */

    'connection' => env('AUDIT_QUEUE_CONNECTION', 'audit'),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Whole months to keep. audit:prune refuses a blank, non-integer, or
    | below-1 value, so a bad setting cannot empty the table. Left uncast
    | here: (int) would accept "6.5".
    |
    */

    'retention_months' => env('AUDIT_RETENTION_MONTHS', 6),

];
