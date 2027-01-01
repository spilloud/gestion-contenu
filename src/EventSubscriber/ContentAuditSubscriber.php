<?php

namespace App\EventSubscriber;

use App\Entity\Client;
use App\Entity\Content;
use App\Entity\ContentActionLog;
use App\Entity\User;
use App\Service\ContentAsanaProjectSync;
use App\Service\ContentWorkflowService;
use App\Service\PublicationDateMover;
use App\Service\VideoAsanaAssigneeSync;
use App\Service\WorkflowJournalFormatter;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ContentAuditSubscriber
{
    /** @var list<array{content: Content, type: string, previousUser: ?User, nextUser: ?User, previousDue: ?\DateTimeImmutable, nextDue: ?\DateTimeImmutable}> */
    private array $asanaSyncQueue = [];

    /** @var list<array{content: Content, previous: ?Client, next: ?Client}> */
    private array $clientMoveQueue = [];

    /** @var list<ContentActionLog> */
    private array $logs = [];

    public function __construct(
        private readonly ContentWorkflowService $workflowService,
        private readonly ContentAsanaProjectSync $contentAsanaProjectSync,
        private readonly VideoAsanaAssigneeSync $videoAsanaAssigneeSync,
        private readonly WorkflowJournalFormatter $journalFormatter,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        private readonly PublicationDateMover $dateMover,
    ) {
    }

    /**
     * onFlush et non preUpdate : une ligne de journal ajoutée pendant preUpdate n'est jamais
     * enregistrée par Doctrine, sauf si un autre flush suit par hasard.
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $this->logs = [];

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Content && !$this->isWorkflowRequest($entity)) {
                $this->auditContent($entity, $uow->getEntityChangeSet($entity));
            }
        }

        $metadata = $em->getClassMetadata(ContentActionLog::class);
        foreach ($this->logs as $log) {
            $uow->computeChangeSet($metadata, $log);
        }
        $this->logs = [];
    }

    /** @param array<string, mixed> $changeSet */
    private function auditContent(Content $entity, array $changeSet): void
    {
        $actor = $this->currentUser();
        $shift = $this->dateMover->shiftFor($entity);

        if (isset($changeSet['status'])) {
            [$oldStatus, $newStatus] = $changeSet['status'];
            $oldName = $oldStatus?->getName() ?? '—';
            $newName = $newStatus?->getName() ?? '—';
            if ($oldName !== $newName) {
                $this->log(
                    $entity,
                    ContentActionLog::TYPE_MANUAL_STATUS,
                    'Statut modifié (fiche)',
                    $this->journalFormatter->enrichTransitionDetail($entity, $oldName, $newName, $actor),
                );
            }
        }

        if (isset($changeSet['scheduledDate'])) {
            [$old, $new] = $changeSet['scheduledDate'];
            $oldDate = $old instanceof \DateTimeInterface ? $old->format('d/m/Y') : '—';
            $newDate = $new instanceof \DateTimeInterface ? $new->format('d/m/Y') : '—';
            if ($oldDate !== $newDate) {
                $source = $this->sourceLabel();
                if ($shift !== null) {
                    $source .= sprintf("\nMontage : %s → %s", $shift['from']->format('d/m/Y'), $shift['to']->format('d/m/Y'));
                }
                $this->log(
                    $entity,
                    ContentActionLog::TYPE_DATE_MOVED,
                    'Date de publication modifiée',
                    $this->journalFormatter->enrichDateChangeDetail('Publication', $oldDate, $newDate, $actor, $source),
                );
            }
        }

        if (isset($changeSet['asanaMontageDueOn'])) {
            [$old, $new] = $changeSet['asanaMontageDueOn'];
            $oldDue = $old instanceof \DateTimeInterface
                ? ($old instanceof \DateTimeImmutable ? $old : \DateTimeImmutable::createFromInterface($old))
                : null;
            $newDue = $new instanceof \DateTimeInterface
                ? ($new instanceof \DateTimeImmutable ? $new : \DateTimeImmutable::createFromInterface($new))
                : null;
            if ($oldDue?->format('Y-m-d') !== $newDue?->format('Y-m-d')) {
                if ($shift === null) {
                    $this->log(
                        $entity,
                        ContentActionLog::TYPE_SCHEDULED_DATE_CHANGED,
                        'Date de montage souhaitée modifiée',
                        $this->journalFormatter->enrichDateChangeDetail(
                            'Montage souhaité',
                            $oldDue?->format('d/m/Y') ?? '—',
                            $newDue?->format('d/m/Y') ?? '—',
                            $actor,
                            $this->sourceLabel(),
                        ),
                    );
                }
                $this->asanaSyncQueue[] = [
                    'content' => $entity,
                    'type' => 'montage_due',
                    'previousUser' => null,
                    'nextUser' => null,
                    'previousDue' => $oldDue,
                    'nextDue' => $newDue,
                ];
            }
        }

        if (isset($changeSet['videoEditor'])) {
            [$old, $new] = $changeSet['videoEditor'];
            $this->logUserChange($entity, 'Délégation montage', 'Monteur', $old, $new, ContentActionLog::TYPE_EDITOR_CHANGED, $actor);
            $this->asanaSyncQueue[] = [
                'content' => $entity,
                'type' => 'montage',
                'previousUser' => $old,
                'nextUser' => $new,
                'previousDue' => null,
                'nextDue' => null,
            ];
        }

        if (isset($changeSet['client'])) {
            [$previousClient, $nextClient] = $changeSet['client'];
            $this->clientMoveQueue[] = [
                'content' => $entity,
                'previous' => $previousClient instanceof Client ? $previousClient : null,
                'next' => $nextClient instanceof Client ? $nextClient : null,
            ];
        }

        if (isset($changeSet['videoCommunityManager'])) {
            [$old, $new] = $changeSet['videoCommunityManager'];
            $this->logUserChange($entity, 'Délégation CM', 'Community manager', $old, $new, ContentActionLog::TYPE_CM_USER_CHANGED, $actor);
            $this->asanaSyncQueue[] = [
                'content' => $entity,
                'type' => 'cm',
                'previousUser' => $old,
                'nextUser' => $new,
                'previousDue' => null,
                'nextDue' => null,
            ];
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->drainClientMoveQueue();

        if ($this->asanaSyncQueue === []) {
            return;
        }

        $queue = $this->asanaSyncQueue;
        $this->asanaSyncQueue = [];

        foreach ($queue as $job) {
            try {
                match ($job['type']) {
                    'montage' => $this->videoAsanaAssigneeSync->syncMontageAssigneeIfChanged(
                        $job['content'],
                        $job['previousUser'],
                        $job['nextUser'],
                    ),
                    'montage_due' => $this->syncMontageDue($job['content'], $job['previousDue'] ?? null, $job['nextDue'] ?? null),
                    'cm' => $this->videoAsanaAssigneeSync->syncSubtitlesAfterCommunityManagerChange(
                        $job['content'],
                        $job['previousUser'],
                        $job['nextUser'],
                    ),
                    default => null,
                };
            } catch (\Throwable) {
                // L'enregistrement Lucy a déjà réussi : un échec Asana ne doit pas faire planter la fiche.
            }
        }
    }

    /**
     * Fait suivre les tâches Asana après un changement de client. Vidée en
     * postFlush : appeler Asana pendant le flush bloquerait l enregistrement.
     */
    private function drainClientMoveQueue(): void
    {
        if ($this->clientMoveQueue === []) {
            return;
        }

        $queue = $this->clientMoveQueue;
        $this->clientMoveQueue = [];

        foreach ($queue as $job) {
            try {
                $this->contentAsanaProjectSync->syncAfterClientChange(
                    $job['content'],
                    $job['previous'],
                    $job['next'],
                );
            } catch (\Throwable) {
                // L enregistrement Lucy a déjà réussi : un échec Asana ne doit
                // pas faire planter la fiche.
            }
        }
    }

    private function logUserChange(
        Content $entity,
        string $journalLabel,
        string $roleLabel,
        mixed $old,
        mixed $new,
        string $actionType,
        ?User $actor,
    ): void {
        $oldUser = $old instanceof User ? $old : null;
        $newUser = $new instanceof User ? $new : null;
        if ($oldUser?->getId() === $newUser?->getId()) {
            return;
        }

        $this->log(
            $entity,
            $actionType,
            $journalLabel,
            $this->journalFormatter->enrichDelegationDetail($roleLabel, $oldUser, $newUser, $actor),
        );
    }

    private function syncMontageDue(Content $content, ?\DateTimeImmutable $previous, ?\DateTimeImmutable $next): void
    {
        if ($this->dateMover->shiftFor($content) === null) {
            $this->videoAsanaAssigneeSync->syncMontageDueOnIfChanged($content, $previous, $next);

            return;
        }

        // Date déplacée : pas de recherche de tâche (lente) ni de commentaire Asana à chaque glisser.
        if (trim((string) $content->getAsanaTaskGid()) === '') {
            $this->dateMover->reportAsana($content, PublicationDateMover::ASANA_NO_TASK);

            return;
        }

        $this->dateMover->reportAsana($content, PublicationDateMover::ASANA_FAILED);
        if ($this->videoAsanaAssigneeSync->syncMontageDueOnIfChanged($content, $previous, $next, false)) {
            $this->dateMover->reportAsana($content, PublicationDateMover::ASANA_OK);
        }
    }

    /**
     * Seules les actions d'une personne connectée sont journalisées ici : les synchros Asana,
     * les commandes et l'API de Lucy écrivent déjà leur propre ligne.
     */
    private function log(Content $entity, string $type, string $label, string $detail): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || $request->isMethodSafe() || $this->currentUser() === null
            || $request->attributes->get('_route') === 'app_video_asana_sync'
        ) {
            return;
        }

        $this->logs[] = $this->workflowService->logFieldChange($entity, $type, $label, $detail, false);
    }

    private function sourceLabel(): string
    {
        return match ((string) $this->requestStack->getCurrentRequest()?->attributes->get('_route')) {
            'app_content_move' => 'Calendrier',
            'app_client_campaign_move' => 'Campagne',
            'app_derush_index' => 'Dérush',
            'app_video_show' => 'Fiche vidéo',
            'app_content_edit' => 'Fiche contenu',
            default => 'Gestion des contenus',
        };
    }

    private function isWorkflowRequest(Content $content): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || $content->getId() === null) {
            return false;
        }

        return (bool) $request->attributes->get('_content_workflow_handled_'.$content->getId());
    }

    private function currentUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
