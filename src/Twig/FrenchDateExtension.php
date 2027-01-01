<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class FrenchDateExtension extends AbstractExtension
{
    private const MONTHS = [
        1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
        'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre',
    ];

    public function getFilters(): array
    {
        return [new TwigFilter('mois_annee', self::monthYear(...))];
    }

    public static function monthYear(\DateTimeInterface|string $date): string
    {
        $date = is_string($date) ? new \DateTimeImmutable($date) : $date;

        return self::MONTHS[(int) $date->format('n')].' '.$date->format('Y');
    }
}
