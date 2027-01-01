<?php

namespace App\Service;

use App\Repository\ContentRepository;

/**
 * Statistiques du mois en cours, tous clients (page Rapports).
 */
final class ContentStatsService
{
    private const PUBLISHED = 'Publiée';

    private const COLORS = [
        'gray' => '#95a5a6', 'taupe' => '#8b7d70', 'canard' => '#0f6b6f', 'violet' => '#6d28d9',
        'bleu-nuit' => '#1e3a8a', 'ardoise' => '#475569', 'green' => '#27ae60', 'lightgreen' => '#2ecc71',
        'sauge' => '#7c9a92', 'menthe' => '#34d399', 'yellow' => '#f1c40f', 'moutarde' => '#cfa500',
        'orange' => '#e67e22', 'corail' => '#fb7185', 'red' => '#e74c3c', 'framboise' => '#be185d',
        'rose-poudre' => '#f9a8d4', 'fuchsia' => '#d946ef',
    ];

    public function __construct(private readonly ContentRepository $contentRepository)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function currentMonth(): array
    {
        $today = new \DateTimeImmutable('today');
        $start = new \DateTimeImmutable('first day of this month midnight');
        $end = new \DateTimeImmutable('last day of this month midnight');

        $weeks = [];
        for ($week = $start->modify('monday this week'); $week <= $end; $week = $week->modify('+7 days')) {
            $weeks[$week->format('Y-m-d')] = [
                'label' => sprintf('S%d (%s)', count($weeks) + 1, $week->format('d/m')),
                'planned' => 0,
                'published' => 0,
                'overdue' => 0,
            ];
        }

        $planned = 0;
        $published = 0;
        $statuses = [];
        $clients = [];
        foreach ($this->rows($start, $end) as $row) {
            $date = \DateTimeImmutable::createFromInterface($row['scheduledDate']);
            $isPublished = $row['status'] === self::PUBLISHED;
            $week = $date->modify('monday this week')->format('Y-m-d');

            ++$planned;
            ++$weeks[$week]['planned'];
            if ($isPublished) {
                ++$published;
                ++$weeks[$week]['published'];
            } elseif ($date < $today) {
                ++$weeks[$week]['overdue'];
            }

            $color = (string) $row['color'];
            $statuses[$row['status']] ??= [
                'count' => 0,
                'color' => str_starts_with($color, '#') ? $color : (self::COLORS[$color] ?? '#64748b'),
            ];
            ++$statuses[$row['status']]['count'];
            $clients[$row['client']] = ($clients[$row['client']] ?? 0) + 1;
        }
        arsort($clients);
        $clients = array_slice($clients, 0, 5, true);

        $previous = count($this->rows($start->modify('-1 month'), $start->modify('-1 day')));

        return [
            'planned' => $planned,
            'published' => $published,
            'completionRate' => $planned > 0 ? (int) round($published / $planned * 100) : 0,
            'trendPercent' => $previous > 0 ? (int) round(($planned - $previous) / $previous * 100) : null,
            'weeklyLabels' => array_column($weeks, 'label'),
            'weeklyPlanned' => array_column($weeks, 'planned'),
            'weeklyPublished' => array_column($weeks, 'published'),
            'weeklyOverdue' => array_column($weeks, 'overdue'),
            'statusLabels' => array_keys($statuses),
            'statusValues' => array_column($statuses, 'count'),
            'statusColors' => array_column($statuses, 'color'),
            'topClientLabels' => array_map('strval', array_keys($clients)),
            'topClientValues' => array_values($clients),
        ];
    }

    /**
     * @return list<array{scheduledDate: \DateTimeInterface, status: string, color: ?string, client: string}>
     */
    private function rows(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->contentRepository->createQueryBuilder('c')
            ->select('c.scheduledDate AS scheduledDate, s.name AS status, s.color AS color, cl.name AS client')
            ->join('c.status', 's')
            ->join('c.client', 'cl')
            ->andWhere('c.scheduledDate BETWEEN :from AND :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult();
    }
}
