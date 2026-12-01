<?php

namespace App\Controller;

use App\Repository\ClientRepository;
use App\Repository\ContentRepository;
use App\Repository\StatusRepository;
use App\Service\DerushService;
use App\Service\VideoMontageDueOnResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/derush')]
class DerushController extends AbstractController
{
    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly ContentRepository $contentRepository,
        private readonly StatusRepository $statusRepository,
        private readonly VideoMontageDueOnResolver $montageDueOnResolver,
        private readonly DerushService $derushService,
    ) {
    }

    #[Route('', name: 'app_derush_index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $defaultClientId = $request->query->getInt('client') ?: null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('derush', $request->request->getString('_token'))) {
                $this->addFlash('error', 'Jeton CSRF invalide.');
                return $this->redirectToRoute('app_derush_index');
            }

            $clientId = $request->request->getInt('client_id');
            if ($clientId <= 0) {
                $this->addFlash('error', 'Sélectionne un client.');
                return $this->redirectToRoute('app_derush_index', array_filter(['client' => $defaultClientId]));
            }

            $client = $this->clientRepository->find($clientId);
            if ($client === null) {
                $this->addFlash('error', 'Client introuvable.');
                return $this->redirectToRoute('app_derush_index');
            }

            // « Ces vidéos sont déjà montées » : pas de montage à planifier ni de tâche Asana monteur.
            $alreadyEdited = $request->request->getBoolean('already_edited');
            $result = $this->derushService->run(
                $client,
                array_values($request->request->all('videos')),
                trim($request->request->getString('rushes_url_global')) ?: null,
                $alreadyEdited,
                array_values(array_filter(array_map('intval', $request->request->all('planned_ids')))),
                $request->request->all('planned_montage_due'),
                ['source' => 'derush'],
            );

            $created = count($result['created']);
            $plannedMoved = count($result['plannedMoved']);
            if ($created > 0 || $plannedMoved > 0 || $result['plannedDatesUpdated'] > 0) {
                $messages = [];
                if ($result['plannedDatesUpdated'] > 0) {
                    $messages[] = sprintf('%d date(s) de montage enregistrée(s).', $result['plannedDatesUpdated']);
                }
                if ($plannedMoved > 0) {
                    $messages[] = sprintf('%d vidéo(s) planifiée(s) passée(s) en montage.', $plannedMoved);
                }
                if ($created > 0) {
                    $messages[] = $alreadyEdited
                        ? sprintf('%d vidéo(s) déjà montée(s) ajoutée(s) au flux (sans tâche de montage).', $created)
                        : sprintf('%d vidéo(s) créée(s).', $created);
                }
                $this->addFlash('success', implode(' ', $messages));
                if ($result['asanaMontageTasks'] > 0) {
                    $this->addFlash('success', sprintf('%d tâche(s) Asana montage créée(s).', $result['asanaMontageTasks']));
                }
                if ($result['cmTaskCreated']) {
                    $this->addFlash('success', 'Tâche Asana de suivi dérush créée pour la CM.');
                } elseif ($result['cmTaskMissing']) {
                    $this->addFlash('warning', 'Tâche Asana suivi CM non créée (projet client ou CM Asana manquant).');
                }
                foreach ($result['skipped'] as $skip) {
                    $this->addFlash('warning', sprintf('« %s » ignorée : %s', $skip['title'], $skip['reason']));
                }
                if ($result['montageTaskMissing']) {
                    $this->addFlash('error', 'Aucune tâche Asana montage (projet client, monteur Asana ou API).');
                }

                return $this->redirectToRoute('app_calendar', ['formats' => [$this->derushService->findVideoFormat()->getId()]]);
            }

            $this->addFlash('error', $result['skipped'] !== []
                ? 'Aucune vidéo créée. '.implode(' ', array_map(
                    static fn (array $s): string => sprintf('« %s » : %s', $s['title'], $s['reason']),
                    $result['skipped'],
                ))
                : 'Aucune vidéo sélectionnée ou créée (vérifie le client, les cases, ou les titres).');
        }

        $clients = $this->clientRepository->findAllOrderedByClientName();
        $selectedClient = null;
        if ($defaultClientId !== null) {
            $selectedClient = $this->clientRepository->find($defaultClientId);
        }

        $videoFormat = $this->derushService->findVideoFormat();
        $plannedStatus = $this->statusRepository->findOneByName(DerushService::PLANNED_STATUS);
        $plannedVideos = [];
        if ($selectedClient !== null && $plannedStatus !== null) {
            $plannedVideos = $this->contentRepository->createQueryBuilder('c')
                ->leftJoin('c.client', 'cl')->addSelect('cl')
                ->leftJoin('c.videoEditor', 'e')->addSelect('e')
                ->andWhere('c.client = :client')
                ->andWhere('c.format = :format')
                ->andWhere('c.status = :status')
                ->setParameter('client', $selectedClient)
                ->setParameter('format', $videoFormat)
                ->setParameter('status', $plannedStatus)
                ->orderBy('c.scheduledDate', 'ASC')
                ->addOrderBy('c.id', 'ASC')
                ->getQuery()
                ->getResult();
        }

        return $this->render('derush/index.html.twig', [
            'clients' => $clients,
            'defaultClientId' => $defaultClientId,
            'plannedVideos' => $plannedVideos,
            'montageDueOnResolver' => $this->montageDueOnResolver,
        ]);
    }
}
