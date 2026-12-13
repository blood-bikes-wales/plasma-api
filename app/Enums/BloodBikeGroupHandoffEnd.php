<?php

namespace App\Enums;

/**
 * Which overall journey end on a delivery request is a blood bike group handoff.
 */
enum BloodBikeGroupHandoffEnd: string
{
    case Collection = 'collection';
    case Delivery = 'delivery';
}
