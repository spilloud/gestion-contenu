<?php

namespace App\Service;

use App\Entity\Content;
use App\Entity\ContentActionLog;
use App\Repository\ContentRepository;
use App\Repository\StatusRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « À relancer » :
 * - upcoming : validations en attente avant une publication d'aujourd'hui ou des 7 prochains jours ;
 * - overdue : date de publication dépassée sans être en « Publiée » → sans doute déjà publié, à confirmer
 *   par l'équipe ou par le contrôle de Lucy dans Metricool.
 */
final class ValidationFollowUp
{
    public const PUBLISHED = 'Publiée';

    private const VALIDATION = [
        'À valider (Client)' => 'client',
        'À valider (CM)' => 'cm',
        'À valider (post)' => 'post',
    ];

    /** Assez avancés pour avoir pu être publiés ; un tournage ou un montage à faire n'a pas pu l'être. */
    private const PUBLISHABLE = self::VALIDATION + [
        'Sous-titres à valider' => 'subtitles',
        'Prête à programmer' => 'ready',
        'Prêt à publier' => 'ready',
        'Programmée' => 'scheduled',
    ];

    private const DAYS_AHEAD = 7;

    public function __construct(
        private readonly ContentRepository $contentRepository,
        private readonly StatusRepository $statusRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly VideoAssigneeResolver $assigneeResolver,
        private readonly ContentFormatHelper $formatHelper,
        private readonly ContentWorkflowService $contentWorkflowService,
    ) {
    }

    /**
     * @return array{upcoming: list<array<string, mixed>>, overdue: list<array<string, mixed>>} Par date de publication
     */
    public function find(?int $cmId = null): array
    {
        $today = new \DateTimeImmutable('today');
        $contents = array_merge($this->overdueContents(), $this->upcomingContents());
        $since = $this->lastStatusChanges($contents);

        $groups = ['upcoming' => [], 'overdue' => []];
        foreach ($contents as $content) {
            $cm = $this->assigneeResolver->resolveCommunityManagerForDisplay($content);
            if ($cmId !== null && $cm?->getId() !== $cmId) {
                continue;
            }
            $date = \DateTimeImmutable::createFromInterface($content->getScheduledDate())->setTime(0, 0);
            $late = (int) $date->diff($today)->format('%r%a');
            $status = (string) $content->getStatus()?->getName();
            $groups[$late > 0 ? 'overdue' : 'upcoming'][] = [
                'id' => $content->getId(),
                'title' => $content->getTitle(),
                'client' => trim((string) $content->getClient()?->getName()),
                'status' => $status,
                'stage' => self::PUBLISHABLE[$status],
                'format' => $content->getFormat()?->getName(),
                'isVideo' => $this->formatHelper->isVideoContent($content),
                'date' => $date,
                'late' => $late,
                'waiting' => (int) ($since[$content->getId()] ?? $content->getCreatedAt())->setTime(0, 0)->diff($today)->format('%a'),
                'cmId' => $cm?->getId(),
                'cmName' => $cm?->getName(),
                'check' => $content->getPublicationCheck(),
                'checkedAt' => $content->getPublicationCheckedAt(),
                'url' => $content->getPublicationUrl(),
            ];
        }

        return $groups;
    }

    /** @return Content[] */
    public function overdueContents(): array
    {
        return $this->contents(array_keys(self::PUBLISHABLE), 'c.scheduledDate < :today', []);
    }

    public function isOverdue(Content $content): bool
    {
        return isset(self::PUBLISHABLE[$content->getStatus()?->getName() ?? ''])
            && $content->getScheduledDate() !== null
            && $content->getScheduledDate()->format('Y-m-d') < date('Y-m-d');
    }

    /** Ne fait rien si le contenu n'est plus dans la liste (déjà confirmé, date repoussée…). */
    public function markPublished(Content $content, string $source): bool
    {
        $status = $this->statusRepository->findOneByName(self::PUBLISHED);
        if ($status === null || !$this->isOverdue($content)) {
            return false;
        }
        $this->contentWorkflowService->applyManualStatusChange($content, $status, $source);

        return true;
    }

    /** @return Content[] */
    private function upcomingContents(): array
    {
        return $this->contents(array_keys(self::VALIDATION), 'c.scheduledDate BETWEEN :today AND :until', [
            'until' => new \DateTimeImmutable('today +'.self::DAYS_AHEAD.' days'),
        ]);
    }

    /**
     * @param list<string>         $statuses
     * @param array<string, mixed> $parameters
     *
     * @return Content[]
     */
    private function contents(array $statuses, string $dates, array $parameters): array
    {
        $qb = $this->contentRepository->createQueryBuilder('c')
            ->innerJoin('c.status', 's')->addSelect('s')
            ->innerJoin('c.client', 'cl')->addSelect('cl')
            ->innerJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('cl.communityManager', 'clcm')->addSelect('clcm')
            ->leftJoin('c.videoCommunityManager', 'cm')->addSelect('cm')
            ->andWhere('s.name IN (:statuses)')
            ->andWhere('cl.isArchived = false')
            ->andWhere($dates)
            ->setParameter('statuses', $statuses)
            ->setParameter('today', new \DateTimeImmutable('today'))
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('c.id', 'ASC');
        foreach ($parameters as $name => $value) {
            $qb->setParameter($name, $value);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param Content[] $contents
     *
     * @return array<int, \DateTimeImmutable>
     */
    private function lastStatusChanges(array $contents): array
    {
        if ($contents === []) {
            return [];
        }
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(l.content) AS id, MAX(l.createdAt) AS at')
            ->from(ContentActionLog::class, 'l')
            ->andWhere('l.content IN (:contents)')
            ->andWhere('l.actionType IN (:types)')
            ->setParameter('contents', $contents)
            ->setParameter('types', [
                ContentActionLog::TYPE_TRANSITION,
                ContentActionLog::TYPE_MANUAL_STATUS,
                ContentActionLog::TYPE_STATUS_CHANGED,
                ContentActionLog::TYPE_STEP_BACK,
            ])
            ->groupBy('l.content')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (string $at): \DateTimeImmutable => new \DateTimeImmutable($at), array_column($rows, 'at', 'id'));
    }
}
