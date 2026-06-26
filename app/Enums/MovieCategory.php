<?php

namespace App\Enums;

enum MovieCategory: string
{
    case NewReleases = 'New Releases';
    case PopularInCinemas = 'Popular in cinemas';
    case RecommendedForYou = 'Recommended for you';
}
