<?php

namespace App\Controller;

use App\Entity\Content;
use App\Entity\Format;
use App\Entity\Status;
use App\Service\ContentWorkflowService;
use App\Form\VideoContentType;
use App\Repository\ClientRepository;
use App\Repository\ContentRepository;
use App\Repository\FormatRepository;
use App\Repository\StatusRepository;
use App\Repository\UserRepository;
use App\Service\AsanaBidirectionalSyncService;
use App\Service\CaptionRequestService;
use App\Service\ContentFormatHelper;
use App\Service\ContentWorkflowViewBuilder;
use App\Service\PublicationDateMover;
use App\Service\SubtitlesReviewAsanaTrigger;
use App\Service\VideoAssigneeResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/videos')]
class VideoController extends AbstractController
{
    use FormCsrfHelperTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentRepository $contentRepository,
        private readonly ClientRepository $clientRepository,
        private readonly StatusRepository $statusRepository,
        private readonly FormatRepository $formatRepository,
        private readonly UserRepository $userRepository,
        private readonly ContentFormatHelper $contentFormatHelper,
        private readonly SubtitlesReviewAsanaTrigger $subtitlesReviewAsanaTrigger,
        private readonly ContentWorkflowViewBuilder $workflowViewBuilder,
        private readonly AsanaBidirectionalSyncService $asanaBidirectionalSync,
        private readonly VideoAssigneeResolver $videoAssigneeResolver,
    ) {
    }

    #[Route('', name: 'app_videos_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $videoFormat = $this->findVideoFormat();

        $clientIds = $request->query->all('clients') ?: null;
        $statusIds = $request->query->all('statuses') ?: null;
        $editorIds = $request->query->all('editors') ?: null;
        $onlyLate = $request->query->getBoolean('retard');
        [$sort, $dir] = $this->resolveListSort($request);

        $qb = $this->contentRepository->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->leftJoin('cl.communityManager', 'cm')->addSelect('cm')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.videoEditor', 'e')->addSelect('e')
            ->andWhere('c.format = :format')
            ->setParameter('format', $videoFormat);

        if ($sort === 'client') {
            $qb->orderBy('cl.name', $dir)->addOrderBy('c.scheduledDate', 'ASC');
        } else {
            $qb->orderBy('c.scheduledDate', $dir)->addOrderBy('cl.name', 'ASC');
        }

        if (!empty($clientIds)) {
            $qb->andWhere('c.client IN (:clientIds)')
                ->setParameter('clientIds', $clientIds);
        }
        if (!empty($statusIds)) {
            $qb->andWhere('c.status IN (:statusIds)')
                ->setParameter('statusIds', $statusIds);
        }
        if (!empty($editorIds)) {
            $qb->andWhere('c.videoEditor IN (:editorIds)')
                ->setParameter('editorIds', $editorIds);
        }
        if ($onlyLate) {
            $this->contentRepository->restrictToLate($qb);
        }

        return $this->render('videos/index.html.twig', [
            'onlyLate' => $onlyLate,
            'videoFormat' => $videoFormat,
            'contents' => $qb->getQuery()->getResult(),
            'clients' => $this->clientRepository->findAllOrderedByClientName(),
            'statuses' => $this->statusRepository->findSelectableForWorkflow(\App\Entity\Status::WORKFLOW_VIDEO),
            'editors' => $this->userRepository->findEditorsOrdered(),
            'selectedClientIds' => $clientIds ?? [],
            'selectedStatusIds' => $statusIds ?? [],
            'selectedEditorIds' => $editorIds ?? [],
            'sort' => $sort,
            'dir' => strtolower($dir),
        ]);
    }

    /**
     * Changement de statut en lot depuis la liste des vidéos.
     * Chaque contenu passe par applyManualStatusChange (journal + effets habituels).
     */
    #[Route('/statut-en-lot', name: 'app_videos_bulk_status', methods: ['POST'])]
    public function bulkStatus(Request $request, ContentWorkflowService $contentWorkflowService): Response
    {
        $returnTo = $this->normalizeReturnTo($request->request->getString('_return_to'), $request)
            ?? $this->generateUrl('app_videos_index');

        if (!$this->isCsrfTokenValid('videos_bulk_status', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide. Rechargez la page.');

            return $this->redirect($returnTo);
        }

        $status = $this->statusRepository->find($request->request->getInt('status_id'));
        $allowed = array_map(
            static fn (Status $s): ?int => $s->getId(),
            $this->statusRepository->findSelectableForWorkflow(Status::WORKFLOW_VIDEO),
        );
        if (!$status instanceof Status || !in_array($status->getId(), $allowed, true)) {
            $this->addFlash('error', 'Choisis un statut dans la liste.');

            return $this->redirect($returnTo);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $request->request->all('ids')))));
        if ($ids === []) {
            $this->addFlash('error', 'Aucune vidéo sélectionnée.');

            return $this->redirect($returnTo);
        }

        $changed = 0;
        $unchanged = 0;
        foreach ($this->contentRepository->findBy(['id' => $ids]) as $content) {
            if (!$this->contentFormatHelper->isVideoContent($content)) {
                continue;
            }
            if ($content->getStatus()?->getId() === $status->getId()) {
                ++$unchanged;
                continue;
            }
            $contentWorkflowService->applyManualStatusChange($content, $status, 'liste vidéos (lot)');
            ++$changed;
        }

        $message = sprintf('%d vidéo(s) passée(s) en « %s ».', $changed, $status->getName());
        if ($unchanged > 0) {
            $message .= sprintf(' %d déjà à ce statut.', $unchanged);
        }
        $this->addFlash('success', $message);

        return $this->redirect($returnTo);
    }

    /**
     * @return array{0: string, 1: string} [sort, dir SQL]
     */
    private function resolveListSort(Request $request): array
    {
        $sort = $request->query->getString('sort', 'date');
        if (!in_array($sort, ['date', 'client'], true)) {
            $sort = 'date';
        }
        // Par défaut : les plus récentes en haut.
        $dir = strtolower($request->query->getString('dir', 'desc')) === 'desc' ? 'DESC' : 'ASC';

        return [$sort, $dir];
    }

    #[Route('/fiche/{id}', name: 'app_video_show', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function show(Content $content, Request $request, ContentWorkflowService $contentWorkflowService, CaptionRequestService $captionRequests, PublicationDateMover $dateMover): Response
    {
        // Accepte aussi les formats "vidéo-like" (ex: carrousel/carousel).
        if (!$this->contentFormatHelper->isVideoContent($content)) {
            throw $this->createNotFoundException();
        }

        $defaultReturnTo = $this->resolveReturnTo($request);

        if ($request->isMethod('GET')) {
            $editorBefore = $content->getVideoEditor();
            $cmBefore = $content->getVideoCommunityManager();
            $this->videoAssigneeResolver->applyClientTeamDefaultsForForm($content);
            if ($content->getVideoEditor() !== $editorBefore || $content->getVideoCommunityManager() !== $cmBefore) {
                $content->setUpdatedAt(new \DateTimeImmutable());
                $this->entityManager->flush();
            }
        }

        $statusBefore = $content->getStatus()?->getId();
        $captionBefore = $content->getVideoCaption();
        $publicationBefore = $content->getScheduledDate();
        $dueBefore = $content->getAsanaMontageDueOn();
        $prompterBefore = $content->getVideoPrompterText();
        $submagicBefore = $content->getVideoSubmagicUrl();
        $form = $this->createForm(VideoContentType::class, $content);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $captionRequests->keepUnseenTexts($content, $captionBefore, $prompterBefore, $submagicBefore, $request);
            $content->setUpdatedAt(new \DateTimeImmutable());
            $dateMover->followPublication($content, $publicationBefore, $dueBefore);
            $this->entityManager->flush();

            $this->subtitlesReviewAsanaTrigger->ensureWhenStatusIsSubtitlesReview($content);
            if ($content->getStatus()?->getId() !== $statusBefore) {
                $contentWorkflowService->reopenVideoTaskForCurrentStage($content);
                $this->entityManager->flush();
            }

            $this->addFlash('success', 'Vidéo enregistrée.');
            if ($notice = $dateMover->messageFor($content)) {
                $this->entityManager->flush();
                $this->addFlash($notice['warning'] ? 'error' : 'success', $notice['text']);
            }

            $returnTo = $this->normalizeReturnTo($request->request->getString('_return_to'), $request) ?? $defaultReturnTo;

            return $this->redirect($returnTo);
        }

        if ($form->isSubmitted() && $this->formHasCsrfError($form)) {
            $this->addFlash('error', 'Jeton de sécurité invalide ou session expirée. Rechargez la page puis réessayez.');
        } elseif ($form->isSubmitted() && !$form->isValid()) {
            $this->addFlash('error', 'Enregistrement impossible — corrigez les champs signalés ci-dessous.');
        }

        return $this->render('videos/show.html.twig', array_merge([
            'content' => $content,
            'form' => $form,
            'returnTo' => $defaultReturnTo,
            'cm_display_name' => $this->videoAssigneeResolver->displayNameForCm($content),
        ], $this->workflowViewBuilder->build($content)));
    }

    #[Route('/fiche/{id}/asana-sync', name: 'app_video_asana_sync', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function asanaSync(Content $content, Request $request): Response
    {
        if (!$this->contentFormatHelper->isVideoContent($content)) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('asana_sync'.$content->getId(), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide. Rechargez la page.');

            return $this->redirectToRoute('app_video_show', ['id' => $content->getId()]);
        }

        $returnTo = $this->normalizeReturnTo($request->request->getString('_return_to'), $request)
            ?? $this->generateUrl('app_video_show', ['id' => $content->getId()]);

        if ($this->asanaBidirectionalSync->syncContent($content, true)) {
            $this->addFlash('success', 'Synchronisation Asana effectuée — fiche mise à jour.');
        } else {
            $this->addFlash('info', 'Aucun changement détecté depuis Asana.');
        }

        return $this->redirect($returnTo);
    }

    private function findVideoFormat(): Format
    {
        foreach ($this->formatRepository->findAllOrdered() as $format) {
            $name = mb_strtolower(trim((string) $format->getName()));
            if ($name === 'vidéo' || $name === 'video') {
                return $format;
            }
        }

        throw $this->createNotFoundException('Format vidéo introuvable (migration non appliquée).');
    }

    private function resolveReturnTo(Request $request): string
    {
        $returnToFromQuery = $this->normalizeReturnTo($request->query->getString('return_to'), $request);
        if ($returnToFromQuery !== null) {
            return $returnToFromQuery;
        }

        $returnToFromReferer = $this->normalizeReturnTo($request->headers->get('referer'), $request);
        if ($returnToFromReferer !== null) {
            return $returnToFromReferer;
        }

        return $this->generateUrl('app_videos_index');
    }

    private function normalizeReturnTo(?string $value, Request $request): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (str_starts_with($value, '/')) {
            return str_starts_with($value, '//') ? null : $value;
        }

        $parts = parse_url($value);
        if ($parts === false || !isset($parts['host']) || !isset($parts['path'])) {
            return null;
        }

        if (strcasecmp((string) $parts['host'], $request->getHost()) !== 0) {
            return null;
        }

        $path = (string) $parts['path'];
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $path !== '' ? $path.$query : null;
    }
}

