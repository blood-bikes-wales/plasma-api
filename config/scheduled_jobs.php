<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Scheduled runs (PLM-47)
    |--------------------------------------------------------------------------
    |
    | The nightly `scheduled-jobs:instantiate` command decides "today" in this
    | timezone, and template pickup times are clock times in it.
    |
    */

    'timezone' => 'Europe/London',

    /*
    | Live jobs created by the nightly run record this user as their creator.
    | It has no Google identity and a reserved .invalid address, so nobody
    | can sign in as it.
    */

    'system_user_email' => 'plasma-system@system.invalid',
    'system_user_name' => 'Plasma (automatic)',

    /*
    | England and Wales bank holidays, copied from
    | https://www.gov.uk/bank-holidays.json ("england-and-wales"). Kept in the
    | repo so the 00:01 run has no network dependency. A run date whose year
    | has no entries here fails closed, so extend the list before 2030.
    */

    'bank_holidays' => [
        '2026-01-01', // New Year's Day
        '2026-04-03', // Good Friday
        '2026-04-06', // Easter Monday
        '2026-05-04', // Early May bank holiday
        '2026-05-25', // Spring bank holiday
        '2026-08-31', // Summer bank holiday
        '2026-12-25', // Christmas Day
        '2026-12-28', // Boxing Day (substitute)
        '2027-01-01', // New Year's Day
        '2027-03-26', // Good Friday
        '2027-03-29', // Easter Monday
        '2027-05-03', // Early May bank holiday
        '2027-05-31', // Spring bank holiday
        '2027-08-30', // Summer bank holiday
        '2027-12-27', // Christmas Day (substitute)
        '2027-12-28', // Boxing Day (substitute)
        '2028-01-03', // New Year's Day (substitute)
        '2028-04-14', // Good Friday
        '2028-04-17', // Easter Monday
        '2028-05-01', // Early May bank holiday
        '2028-05-29', // Spring bank holiday
        '2028-08-28', // Summer bank holiday
        '2028-12-25', // Christmas Day
        '2028-12-26', // Boxing Day
        '2029-01-01', // New Year's Day
        '2029-03-30', // Good Friday
        '2029-04-02', // Easter Monday
        '2029-05-07', // Early May bank holiday
        '2029-05-28', // Spring bank holiday
        '2029-08-27', // Summer bank holiday
        '2029-12-25', // Christmas Day
        '2029-12-26', // Boxing Day
    ],

];
