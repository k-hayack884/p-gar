<?php

namespace App\Domain\Orchid;

/** Approved thresholds from docs/orchid-temperature-alert-thresholds.md. */
final class TemperatureAlertThresholds
{
    public const VERSION = '2026-12-14';

    public const SOURCE = 'docs/orchid-temperature-alert-thresholds.md';

    // Caution, danger, evidence, confidence.
    public const COLD = [
        'phalaenopsis' => [15, 13, 'Tokai City; AOS', 'medium'],
        'mini_phalaenopsis' => [15, 13, 'Phalaenopsis extrapolation', 'low'],
        'cymbidium' => [10, 5, 'JOGA; AOS; Tokai City', 'high'],
        'dendrobium_kingianum' => [10, 5, 'JOGA; Tokai City', 'medium'],
        'dendrobium_phalaen' => [15, 15, 'Tokai City; AOS', 'medium'],
        'dendrobium_nobile' => [null, 5, 'JOGA; Tokai City', 'high'],
        'cattleya' => [12, 10, 'Mie Prefecture; AOS', 'medium'],
        'mini_cattleya' => [12, 8, 'JOGA', 'high'],
        'vanda' => [15, 10, 'JOGA; AOS', 'medium'],
        'paphiopedilum' => [10, 7, 'JOGA; Mie Prefecture', 'medium'],
        'furan' => [null, 0, 'Frost-free cultivation; no numerical source', 'low'],
        'coelogyne' => [null, null, 'Threshold varies by species', null],
        'catasetum' => [10, 10, 'AOS', 'medium'],
        'epidendrum' => [10, 5, 'AOS California trial', 'low'],
        'oncidium' => [10, 5, 'JOGA; Tokai City (thin-leaved types)', 'medium'],
        'lycaste' => [null, 5, 'JOGA', 'high'],
        'zygopetalum' => [10, 8, 'JOGA', 'medium'],
        'odontoglossum' => [11, null, 'RHS; JOGA', 'medium'],
        'other_orchid' => [null, null, null, null],
    ];

    public const HEAT = [
        'phalaenopsis' => [32, 35, 'AOS', 'medium'],
        'mini_phalaenopsis' => [32, 35, 'AOS; phalaenopsis extrapolation', 'medium'],
        'cattleya' => [30, 35, 'AOS', 'medium'],
        'mini_cattleya' => [30, 35, 'AOS; cattleya extrapolation', 'medium'],
        'vanda' => [35, 41, 'AOS', 'medium'],
        'oncidium' => [30, 35, 'AOS', 'medium'],
        'lycaste' => [30, 38, 'JOGA (caution); AOS general guidance (danger)', 'low'],
    ];

    public const HEAT_FALLBACK = [null, 38, 'AOS general guidance', 'low'];
}
