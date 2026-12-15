<?php

namespace App\Enums;

/**
 * Preferred UI text size for a signed-in user (SPA presentation preference).
 */
enum FontScale: string
{
    case Small = 'small';
    case Default = 'default';
    case Large = 'large';
    case ExtraLarge = 'extraLarge';
}
