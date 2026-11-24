<?php

namespace App\Domain\ValueObjects;

final class OrchidPlant
{
    public const UNIDENTIFIED = 'unidentified';

    public const CATEGORIES = [
        'phalaenopsis', 'mini_phalaenopsis', 'cymbidium', 'dendrobium_kingianum',
        'dendrobium_phalaen', 'dendrobium_nobile', 'cattleya', 'mini_cattleya',
        'vanda', 'paphiopedilum', 'furan', 'coelogyne', 'catasetum', 'epidendrum',
        'oncidium', 'lycaste', 'zygopetalum', 'odontoglossum', 'other_orchid',
    ];

    public const POTS = ['terracotta', 'slit', 'plastic', 'cork_mount'];

    public const MEDIA = ['sphagnum', 'bark_chips', 'orchid_mix', 'none', 'other'];
}
