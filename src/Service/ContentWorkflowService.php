<?php

namespace App\Service;

use App\Entity\Content;
use App\Entity\ContentActionLog;
use App\Entity\Status;
use App\Entity\User;
use App\Repository\StatusRepository;
use App\Workflow\ContentWorkflowRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

final class ContentWorkflowService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StatusRepository $statusRepository,
        private readonly ContentWorkflowRegistry $registry,
        private readonly ContentFormatHelper $formatHelper,
        private readonly AsanaService $asanaService,
        private readonly SubtitlesReviewAsanaTrigger $subtitlesReviewAsanaTrigger,
        private readonly VideoMontageAsanaTrigger $montageAsanaTrigger,
        private readonly VideoAssigneeResolver $assigneeResolver,
        private readonly WorkflowJournalFormatter $journalFormatter,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param string|null $actorLabel Auteur affiché quand il n'y a pas d'utilisateur connecté (ex. « Lucy (API) »).
     */
    public function logCreation(Content $content, ?string $actorLabel = null): void
    {
        $statusName = $content->getStatus()?->getName() ?? '—';
        $actor = $actorLabel ?? $this->journalFormatter->formatActor($this->currentUser());
        $lines = ['Statut initial : '.$statusName, 'Par : '.$actor];
        $this->persistLog(
            $content,
            ContentActionLog::TYPE_CREATED,
            'Contenu créé',
            implode("\n", $lines),
        );
    }

    /**
     * @param string|null $actorLabel Auteur affiché sans utilisateur connecté (ex. « Lucy (API) »).
     *
     * @return array{ok: bool, message?: string}
     */
    public function applyTransition(Content $content, string $actionId, bool $fromAsana = false, ?string $asanaActorName = null, ?string $actorLabel = null): array
    {
        $transition = $this->registry->getTransition($actionId, $content);
        if ($transition === null) {
            return ['ok' => false, 'message' => 'Action inconnue.'];
        }

        $currentName = $content->getStatus()?->getName() ?? '';
        if (!in_array($currentName, $transition['from'], true)) {
            return ['ok' => false, 'message' => 'Cette action n\'est pas disponible à l\'étape actuelle.'];
        }

        $newStatus = $this->statusRepository->findOneByName($transition['to']);
        if ($newStatus === null) {
            return ['ok' => false, 'message' => sprintf('Statut « %s » introuvable (migration ?).', $transition['to'])];
        }

        $oldName = $currentName;
        $this->markWorkflowHandled($content);
        $content->setStatus($newStatus);
        $content->setUpdatedAt(new \DateTimeImmutable());

        foreach ($transition['effects'] as $effect) {
            $this->applyEffect($content, $effect, $fromAsana);
        }

        $actorOverride = $actorLabel;
        if ($fromAsana) {
            $actorOverride = ($asanaActorName !== null && trim($asanaActorName) !== '')
                ? trim($asanaActorName).' (via Asana)'
                : 'Asana (auteur inconnu)';
        }

        $this->persistLog(
            $content,
            ContentActionLog::TYPE_TRANSITION,
            $transition['label'],
            $this->journalFormatter->enrichTransitionDetail(
                $content,
                $oldName,
                $newStatus->getName() ?? '',
                $this->currentUser(),
                $actorOverride,
            ),
        );

        $this->entityManager->flush();
        $this->afterStatusChange($content, $oldName, $newStatus->getName() ?? '', $actorLabel);

        return ['ok' => true];
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public function stepBack(Content $content): array
    {
        $previousName = $this->registry->previousStatusName($content);
        if ($previousName === null) {
            return ['ok' => false, 'message' => 'Impossible de reculer depuis cette étape.'];
        }

        $newStatus = $this->statusRepository->findOneByName($previousName);
        if ($newStatus === null) {
            return ['ok' => false, 'message' => 'Statut précédent introuvable.'];
        }

        $oldName = $content->getStatus()?->getName() ?? '—';
        $this->markWorkflowHandled($content);
        $content->setStatus($newStatus);
        $content->setUpdatedAt(new \DateTimeImmutable());

        $this->persistLog(
            $content,
            ContentActionLog::TYPE_STEP_BACK,
            'Recul d\'une étape',
            $this->journalFormatter->enrichTransitionDetail(
                $content,
                $oldName,
                $previousName,
                $this->currentUser(),
            ),
        );

        $this->entityManager->flush();
        $this->afterStatusChange($content, $oldName, $previousName);

        return ['ok' => true];
    }

    public function applyManualStatusChange(Content $content, Status $newStatus, ?string $source = 'manuel'): void
    {
        $oldName = $content->getStatus()?->getName() ?? '—';
        if ($oldName === ($newStatus->getName() ?? '')) {
            return;
        }

        $this->markWorkflowHandled($content);
        $content->setStatus($newStatus);
        $content->setUpdatedAt(new \DateTimeImmutable());

        $this->persistLog(
            $content,
            ContentActionLog::TYPE_MANUAL_STATUS,
            'Changement de statut (manuel)',
            $this->journalFormatter->enrichTransitionDetail(
                $content,
                $oldName,
                $newStatus->getName() ?? '',
                $this->currentUser(),
            )."\nSource : ".$source,
        );

        $this->entityManager->flush();
        $this->afterStatusChange($content, $oldName, $newStatus->getName() ?? '');
    }

    public function logFieldChange(Content $content, string $actionType, string $label, string $detail, bool $flush = true): ContentActionLog
    {
        $log = $this->persistLog($content, $actionType, $label, $detail);
        if ($flush) {
            $this->entityManager->flush();
        }

        return $log;
    }

    private function markWorkflowHandled(Content $content): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null && $content->getId() !== null) {
            $request->attributes->set('_content_workflow_handled_'.$content->getId(), true);
        }
    }

    private function applyEffect(Content $content, string $effect, bool $fromAsana = false): void
    {
        match ($effect) {
            'set_subtitles_yes' => $content->setVideoHasSubtitles(true),
            'set_subtitles_no' => $content->setVideoHasSubtitles(false),
            'complete_asana_montage' => $fromAsana ? null : $this->completeMontageAsanaTask($content),
            'complete_asana_subtitles' => $fromAsana ? null : $this->completeSubtitlesAsanaTask($content),
            'trigger_subtitles_asana' => null,
            default => null,
        };
    }

    private function completeSubtitlesAsanaTask(Content $content): void
    {
        $gid = trim((string) ($content->getAsanaSubtitlesTaskGid() ?? ''));
        if ($gid === '' || !$this->asanaService->isEnabled()) {
            return;
        }

        $user = $this->currentUser();
        $actor = $user instanceof User ? ($user->getName() ?? $user->getUserIdentifier()) : '—';
        $this->asanaService->addCommentToTask($gid, "Sous-titres validés (via Gestion des contenus).\nPar : @$actor");
        $this->asanaService->completeTask($gid);
    }

    private function completeMontageAsanaTask(Content $content): void
    {
        $gid = $this->montageAsanaTrigger->resolveMontageTaskLink($content, false);
        if (!$gid || !$this->asanaService->isEnabled()) {
            return;
        }

        $user = $this->currentUser();
        $actor = $user instanceof User ? ($user->getName() ?? $user->getUserIdentifier()) : '—';
        $this->asanaService->addCommentToTask($gid, "Montage terminé (via Gestion des contenus).\nPar : @$actor");
        $this->asanaService->completeTask($gid);
    }

    private function afterStatusChange(Content $content, string $from, string $to, ?string $actorLabel = null): void
    {
        if (!$this->formatHelper->isVideoContent($content)) {
            $this->completePostProductionAsanaIfNeeded($content, $from, $to);
            $this->reopenPostProductionAsanaIfStepBack($content, $from, $to);

            return;
        }

        if (!$this->asanaService->isEnabled()) {
            $this->subtitlesReviewAsanaTrigger->ensureWhenStatusIsSubtitlesReview($content);

            return;
        }

        if ($to === 'Montage à faire') {
            $montageGidBefore = $content->getAsanaTaskGid();
            $this->montageAsanaTrigger->ensureWhenMontageQueued($content, false);
            $this->logAsanaSideEffect($content, $montageGidBefore, $content->getAsanaTaskGid(), 'montage');
        }

        $gid = $this->montageAsanaTrigger->resolveMontageTaskLink($content, false);
        if ($gid) {
            $user = $this->currentUser();
            $actor = $user instanceof User ? ($user->getName() ?? $user->getUserIdentifier()) : ($actorLabel ?? '—');
            $text = trim("Statut : $from → $to\nPar : @$actor");
            $this->asanaService->addCommentToTask($gid, $text);
        }

        $subtitlesGidBefore = $content->getAsanaSubtitlesTaskGid();
        $this->subtitlesReviewAsanaTrigger->ensureWhenStatusIsSubtitlesReview($content);
        $this->logAsanaSideEffect($content, $subtitlesGidBefore, $content->getAsanaSubtitlesTaskGid(), 'subtitles');

        $this->reopenVideoTaskForCurrentStage($content, $actorLabel);

        $this->entityManager->flush();
    }

    /**
     * La tâche Asana de l'étape où arrive la vidéo doit être ouverte : si elle est restée cochée,
     * la synchro (15 min) y verrait une étape terminée et ferait ré-avancer la vidéo aussitôt.
     */
    public function reopenVideoTaskForCurrentStage(Content $content, ?string $actorLabel = null): void
    {
        [$gid, $label] = match ($content->getStatus()?->getName()) {
            'Montage à faire' => [$content->getAsanaTaskGid(), 'Tâche Asana montage rouverte'],
            'Sous-titres à valider' => [$content->getAsanaSubtitlesTaskGid(), 'Tâche Asana relecture CM rouverte'],
            default => [null, ''],
        };

        $this->reopenAsanaTaskIfCompleted($content, $gid, $label, $actorLabel);
    }

    /**
     * Posts : uniquement en cas de recul. En avançant, la tâche cochée fait volontairement
     * passer « Brouillon (idée) » puis « En préparation ».
     */
    private function reopenPostProductionAsanaIfStepBack(Content $content, string $from, string $to): void
    {
        if (!in_array($to, ['Brouillon (idée)', 'En préparation'], true)) {
            return;
        }

        $order = ContentWorkflowRegistry::STANDARD_ORDER;
        $fromIndex = array_search($from, $order, true);
        if ($fromIndex === false || $fromIndex <= array_search($to, $order, true)) {
            return;
        }

        $this->reopenAsanaTaskIfCompleted($content, $content->getAsanaTaskGid(), 'Tâche Asana création post rouverte');
        $this->entityManager->flush();
    }

    private function reopenAsanaTaskIfCompleted(Content $content, ?string $gid, string $label, ?string $actorLabel = null): void
    {
        $gid = trim((string) $gid);
        if ($gid === '' || !$this->asanaService->isEnabled()) {
            return;
        }

        $task = $this->asanaService->fetchTask($gid);
        if ($task === null || empty($task['completed'])) {
            return;
        }

        $reopened = $this->asanaService->reopenTask($gid);
        $statusName = $content->getStatus()?->getName() ?? '—';
        $actor = $actorLabel ?? $this->journalFormatter->formatActor($this->currentUser());
        if ($reopened) {
            $this->asanaService->addCommentToTask($gid, "Tâche rouverte : contenu revenu en « $statusName » (via Gestion des contenus).");
        }

        $this->persistLog(
            $content,
            ContentActionLog::TYPE_ASANA_SYNC,
            $reopened ? $label : 'Tâche Asana à rouvrir à la main',
            ($reopened ? '' : "Asana n'a pas répondu : décochez la tâche, sinon le contenu ré-avancera.\n")
                ."Étape : $statusName\nPar : $actor",
        );
    }

    private function completePostProductionAsanaIfNeeded(Content $content, string $from, string $to): void
    {
        if (!$this->asanaService->isEnabled()) {
            return;
        }

        $advanceStatuses = ['À valider (post)', 'Prêt à publier', 'Publiée'];
        if (!in_array($to, $advanceStatuses, true)) {
            return;
        }

        $gid = trim((string) ($content->getAsanaTaskGid() ?? ''));
        if ($gid === '') {
            return;
        }

        $task = $this->asanaService->fetchTask($gid);
        if ($task === null || !empty($task['completed'])) {
            return;
        }

        $user = $this->currentUser();
        $actor = $user instanceof User ? ($user->getName() ?? $user->getUserIdentifier()) : '—';
        $this->asanaService->addCommentToTask(
            $gid,
            "Création post avancée dans Lucy : $from → $to\nPar : @$actor",
        );
        if ($this->asanaService->completeTask($gid)) {
            $this->persistLog(
                $content,
                ContentActionLog::TYPE_ASANA_SYNC,
                'Tâche Asana création post terminée',
                implode("\n", [
                    'Tâche Asana cochée depuis Lucy.',
                    "Statut : $from → $to",
                    'Par : '.$this->journalFormatter->formatActor($user),
                ]),
            );
            $this->entityManager->flush();
        }
    }

    private function logAsanaSideEffect(Content $content, ?string $beforeGid, ?string $afterGid, string $kind): void
    {
        if ($afterGid === null || $afterGid === $beforeGid) {
            return;
        }

        $assignee = $kind === 'montage'
            ? $content->getVideoEditor()
            : $this->assigneeResolver->resolveCommunityManagerForDisplay($content);

        $lines = [
            'Tâche Asana : '.$afterGid,
            'Pour : '.$this->journalFormatter->formatActor($assignee),
            'Par : '.$this->journalFormatter->formatActor($this->currentUser()),
        ];

        $this->persistLog(
            $content,
            ContentActionLog::TYPE_ASANA_SYNC,
            $kind === 'montage' ? 'Tâche Asana montage créée' : 'Tâche Asana relecture CM créée',
            implode("\n", $lines),
        );
    }

    private function persistLog(Content $content, string $type, string $label, ?string $detail): ContentActionLog
    {
        $log = new ContentActionLog();
        $log->setContent($content);
        $log->setActionType($type);
        $log->setLabel($label);
        $log->setDetail($detail);
        $log->setUser($this->currentUser());
        $this->entityManager->persist($log);

        return $log;
    }

    private function currentUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
