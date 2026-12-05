<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Content;
use App\Entity\Format;
use App\Entity\Status;
use App\Repository\ContentRepository;
use App\Repository\FormatRepository;
use App\Repository\StatusRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Logique du dérush, partagée par la page Dérush (DerushController) et l'API Lucy (POST /api/ai/derush).
 *
 * Une demande = un client, des vidéos à créer, éventuellement des vidéos « Tournage à prévoir » à passer
 * en « Montage à faire ». Effets Asana identiques dans les deux cas (tâches montage + suivi CM).
 */
final class DerushService
{
    public const PLANNED_STATUS = 'Tournage à prévoir';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentRepository $contentRepository,
        private readonly FormatRepository $formatRepository,
        private readonly StatusRepository $statusRepository,
        private readonly ContentWorkflowService $contentWorkflowService,
        private readonly VideoAssigneeResolver $videoAssigneeResolver,
        private readonly VideoMontageAsanaTrigger $montageAsanaTrigger,
        private readonly VideoMontageDueOnResolver $montageDueOnResolver,
        private readonly DerushCmAsanaTrigger $derushCmAsanaTrigger,
        private readonly AsanaBidirectionalSyncService $asanaBidirectionalSync,
        private readonly SubtitlesReviewAsanaTrigger $subtitlesReviewAsanaTrigger,
    ) {
    }

    /**
     * @param list<array{title?: mixed, has_subtitles?: mixed, date?: mixed, montage_due_on?: mixed, prompter_text?: mixed}> $rows
     * @param list<int>                                                                                 $plannedIds
     * @param array<int|string, mixed>                                                                  $plannedMontageDue
     * @param array{
     *     source?: string,
     *     actorLabel?: ?string,
     *     dryRun?: bool,
     *     duplicateWindowMinutes?: int,
     * } $options
     *
     * @return array{
     *     created: list<array{id: ?int, title: string, status: string, scheduledDate: string}>,
     *     duplicates: list<array{id: ?int, title: string}>,
     *     plannedMoved: list<array{id: ?int, title: string}>,
     *     plannedDatesUpdated: int,
     *     skipped: list<array{title: string, reason: string}>,
     *     asanaMontageTasks: int,
     *     cmTaskCreated: bool,
     *     cmTaskMissing: bool,
     *     montageTaskMissing: bool,
     *     dryRun: bool,
     * }
     */
    public function run(
        Client $client,
        array $rows,
        ?string $rushesUrl,
        bool $alreadyEdited,
        array $plannedIds = [],
        array $plannedMontageDue = [],
        array $options = [],
    ): array {
        $source = $options['source'] ?? 'derush';
        $actorLabel = $options['actorLabel'] ?? null;
        $dryRun = (bool) ($options['dryRun'] ?? false);
        $duplicateWindow = (int) ($options['duplicateWindowMinutes'] ?? 0);

        if ($alreadyEdited) {
            $plannedIds = [];
            $plannedMontageDue = [];
        }

        $result = [
            'created' => [],
            'duplicates' => [],
            'plannedMoved' => [],
            'plannedDatesUpdated' => 0,
            'skipped' => [],
            'asanaMontageTasks' => 0,
            'cmTaskCreated' => false,
            'cmTaskMissing' => false,
            'montageTaskMissing' => false,
            'dryRun' => $dryRun,
        ];

        $newContents = [];
        $derushedContents = [];
        $touchedContents = [];

        $videoFormat = $this->findVideoFormat();
        $statusMontageAFaire = $this->findOrCreateVideoStatus('Montage à faire', Status::COLOR_ORANGE, 30);

        // 0) Mise à jour des dates de montage souhaitées (vidéos planifiées affichées).
        foreach ($plannedMontageDue as $idStr => $dateStr) {
            $content = $this->findClientVideo((int) $idStr, $client, $videoFormat);
            if ($content === null) {
                continue;
            }

            $due = $this->montageDueOnResolver->parseOrDefault(is_string($dateStr) ? $dateStr : null, $content);
            if ($content->getAsanaMontageDueOn()?->format('Y-m-d') !== $due->format('Y-m-d')) {
                if (!$dryRun) {
                    $content->setAsanaMontageDueOn($due);
                    $touchedContents[$content->getId()] = $content;
                }
                ++$result['plannedDatesUpdated'];
            }
        }

        // 1) Vidéos planifiées par les CM : « dérush fait » => Montage à faire.
        foreach (array_unique(array_map('intval', $plannedIds)) as $id) {
            $content = $this->findClientVideo($id, $client, $videoFormat);
            if ($content === null || $content->getStatus()?->getName() !== self::PLANNED_STATUS) {
                $result['skipped'][] = [
                    'title' => $content?->getTitle() ?? ('#'.$id),
                    'reason' => $content === null
                        ? 'Vidéo introuvable pour ce client.'
                        : sprintf('Pas en « %s ».', self::PLANNED_STATUS),
                ];
                continue;
            }

            $result['plannedMoved'][] = ['id' => $content->getId(), 'title' => (string) $content->getTitle()];
            if ($dryRun) {
                continue;
            }

            $this->videoAssigneeResolver->applyClientTeamDefaultsForForm($content);
            if ($rushesUrl !== null) {
                $content->setVideoRushesUrl($rushesUrl);
            }
            $this->contentWorkflowService->applyManualStatusChange($content, $statusMontageAFaire, $source);
            $touchedContents[$content->getId()] = $content;
            $derushedContents[] = $content;
        }

        // 2) Création des nouvelles vidéos.
        $seenTitles = [];
        foreach ($rows as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $key = mb_strtolower($title);
            if (isset($seenTitles[$key])) {
                $result['skipped'][] = ['title' => $title, 'reason' => 'Titre en double dans la demande.'];
                continue;
            }
            $seenTitles[$key] = true;

            if ($duplicateWindow > 0 && ($existing = $this->findRecentDuplicate($client, $videoFormat, $title, $duplicateWindow)) !== null) {
                $result['duplicates'][] = ['id' => $existing->getId(), 'title' => $title];
                continue;
            }

            $hasSubtitles = in_array($row['has_subtitles'] ?? '', ['1', 1, true, 'true', 'on'], true);
            $prompterText = isset($row['prompter_text']) && is_string($row['prompter_text']) ? $row['prompter_text'] : null;
            $rowDate = isset($row['date']) && is_scalar($row['date']) ? (string) $row['date'] : null;
            $parsedDate = $this->montageDueOnResolver->parseOptional($rowDate);
            if ($rowDate !== null && trim($rowDate) !== '' && $parsedDate === null) {
                $result['skipped'][] = ['title' => $title, 'reason' => 'Date illisible (format attendu AAAA-MM-JJ).'];
                continue;
            }

            if ($alreadyEdited) {
                // La date = date de publication (obligatoire, pas de J+14 automatique).
                if ($parsedDate === null) {
                    $result['skipped'][] = ['title' => $title, 'reason' => 'Date de publication manquante (obligatoire pour les vidéos déjà montées).'];
                    continue;
                }

                $statusName = $hasSubtitles ? 'Sous-titres à valider' : 'À valider (CM)';
                $result['created'][] = ['id' => null, 'title' => $title, 'status' => $statusName, 'scheduledDate' => $parsedDate->format('Y-m-d')];
                if ($dryRun) {
                    continue;
                }

                $content = new Content();
                $content
                    ->setTitle($title)
                    ->setClient($client)
                    ->setScheduledDate(\DateTime::createFromImmutable($parsedDate))
                    ->setFormat($videoFormat)
                    ->setStatus($this->findOrCreateVideoStatus(
                        $statusName,
                        Status::COLOR_YELLOW,
                        $hasSubtitles ? 170 : 180,
                    ))
                    ->setVideoHasSubtitles($hasSubtitles)
                    ->setVideoPrompterText($prompterText)
                    ->setVideoEditUrl($rushesUrl);

                $this->videoAssigneeResolver->applyClientTeamDefaultsForForm($content);
                $this->entityManager->persist($content);
                $newContents[] = $content;
                $derushedContents[] = $content;
                // Volontairement absent de $touchedContents : aucune tâche Asana de montage.
                continue;
            }

            // Dérush normal : publication par défaut à J+14 ; la date saisie = date de montage souhaitée.
            $scheduledDate = (new \DateTimeImmutable('today'))->modify('+14 days');
            $result['created'][] = ['id' => null, 'title' => $title, 'status' => 'Montage à faire', 'scheduledDate' => $scheduledDate->format('Y-m-d')];
            if ($dryRun) {
                continue;
            }

            $montageDue = $parsedDate
                ?? $this->montageDueOnResolver->parseOptional(isset($row['montage_due_on']) && is_scalar($row['montage_due_on']) ? (string) $row['montage_due_on'] : null)
                ?? $this->montageDueOnResolver->defaultFromPublication($scheduledDate);

            $content = new Content();
            $content
                ->setTitle($title)
                ->setClient($client)
                ->setScheduledDate($scheduledDate)
                ->setFormat($videoFormat)
                ->setStatus($statusMontageAFaire)
                ->setVideoHasSubtitles($hasSubtitles)
                ->setVideoPrompterText($prompterText)
                ->setVideoRushesUrl($rushesUrl)
                ->setAsanaMontageDueOn($montageDue);

            $this->videoAssigneeResolver->applyClientTeamDefaultsForForm($content);
            $this->entityManager->persist($content);
            $newContents[] = $content;
            $derushedContents[] = $content;
            $touchedContents['new_'.count($newContents)] = $content;
        }

        if ($dryRun) {
            return $result;
        }

        $touchedList = array_values($touchedContents);
        if ($touchedList === [] && $newContents === []) {
            return $result;
        }

        $this->entityManager->flush();

        foreach ($newContents as $content) {
            $this->contentWorkflowService->logCreation($content, $actorLabel);
        }
        if ($newContents !== []) {
            $this->entityManager->flush();
        }

        // Ids réels des contenus créés (même ordre que $result['created']).
        foreach ($newContents as $i => $content) {
            $result['created'][$i]['id'] = $content->getId();
        }

        if ($alreadyEdited) {
            // Même effet que l'arrivée normale en « Sous-titres à valider » : tâche Asana relecture pour la CM.
            foreach ($newContents as $content) {
                $this->subtitlesReviewAsanaTrigger->ensureWhenStatusIsSubtitlesReview($content);
            }
        }

        $result['asanaMontageTasks'] = $touchedList !== [] ? $this->montageAsanaTrigger->ensureBatchForDerush($touchedList) : 0;
        if ($result['asanaMontageTasks'] > 0 || $result['plannedDatesUpdated'] > 0) {
            $this->entityManager->flush();
        }

        $asanaConfigured = getenv('ASANA_ACCESS_TOKEN') !== false && trim((string) getenv('ASANA_ACCESS_TOKEN')) !== '';

        if ($derushedContents !== []) {
            $cmTaskGid = $this->derushCmAsanaTrigger->createFollowUpTask($client, $derushedContents, $rushesUrl, $alreadyEdited);
            if ($cmTaskGid !== null) {
                $this->asanaBidirectionalSync->registerDerushFollowUpTask($client, $derushedContents, $cmTaskGid);
                $this->entityManager->flush();
            }
            $result['cmTaskCreated'] = $cmTaskGid !== null;
            $result['cmTaskMissing'] = $cmTaskGid === null && $asanaConfigured;
        }

        if (!$alreadyEdited && $result['asanaMontageTasks'] === 0 && $asanaConfigured) {
            foreach ($touchedList as $c) {
                if ($c->getStatus()?->getName() === 'Montage à faire' && $c->getAsanaTaskGid() === null) {
                    $result['montageTaskMissing'] = true;
                    break;
                }
            }
        }

        return $result;
    }

    public function findVideoFormat(): Format
    {
        foreach ($this->formatRepository->findAllOrdered() as $format) {
            $name = mb_strtolower(trim((string) $format->getName()));
            if ($name === 'vidéo' || $name === 'video') {
                return $format;
            }
        }

        // fallback: create if missing (safe for fresh DBs)
        $format = new Format();
        $format->setName('vidéo');
        $format->setSortOrder(999);
        $this->entityManager->persist($format);
        $this->entityManager->flush();

        return $format;
    }

    private function findClientVideo(int $id, Client $client, Format $videoFormat): ?Content
    {
        if ($id <= 0) {
            return null;
        }
        $content = $this->contentRepository->find($id);
        if (!$content instanceof Content
            || $content->getClient()?->getId() !== $client->getId()
            || $content->getFormat()?->getId() !== $videoFormat->getId()) {
            return null;
        }

        return $content;
    }

    /**
     * Protection anti-doublon (API) : même client, même titre, vidéo créée il y a moins de N minutes.
     */
    private function findRecentDuplicate(Client $client, Format $videoFormat, string $title, int $minutes): ?Content
    {
        return $this->contentRepository->createQueryBuilder('c')
            ->andWhere('c.client = :client')
            ->andWhere('c.format = :format')
            ->andWhere('LOWER(c.title) = :title')
            ->andWhere('c.createdAt >= :since')
            ->setParameter('client', $client)
            ->setParameter('format', $videoFormat)
            ->setParameter('title', mb_strtolower($title))
            ->setParameter('since', new \DateTimeImmutable(sprintf('-%d minutes', $minutes)))
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function findOrCreateVideoStatus(string $name, string $color, int $sortOrder): Status
    {
        $existing = $this->statusRepository->findOneByName($name);
        if ($existing !== null) {
            return $existing;
        }

        $status = new Status();
        $status->setName($name);
        $status->setColor($color);
        $status->setSortOrder($sortOrder);
        $status->setWorkflow(Status::WORKFLOW_VIDEO);
        $this->entityManager->persist($status);
        $this->entityManager->flush();

        return $status;
    }
}
