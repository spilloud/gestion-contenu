<?php

namespace App\Controller;

use App\Entity\Client;
use App\Entity\Status;
use App\Entity\User;
use App\Repository\ClientRepository;
use App\Repository\ContentRepository;
use App\Repository\StatusRepository;
use App\Service\ValidationFollowUp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accueil : quelques compteurs « à faire » cliquables, puis les grandes briques vers les menus.
 * Chaque compteur ouvre la liste filtrée exactement sur les contenus comptés.
 */
class DefaultController extends AbstractController
{
    private const QUICK_CLIENTS = 8;
    private const FOLLOW_UPS = 3;

    public function __construct(
        private readonly ContentRepository $contentRepository,
        private readonly ClientRepository $clientRepository,
        private readonly StatusRepository $statusRepository,
        private readonly ValidationFollowUp $validationFollowUp,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if ($user->isClientAccount()) {
            return $this->redirectToRoute('app_client_agenda_home');
        }

        $isAdmin = in_array(User::ROLE_ADMIN, $user->getRoles(), true);
        $clients = $this->clientRepository->findAllOrderedByClientName();
        $myClients = array_values(array_filter(
            $clients,
            static fn (Client $c): bool => $c->getCommunityManager()?->getId() === $user->getId(),
        ));

        // Les monteurs ne relancent personne : bloc réservé aux CM (leurs contenus) et aux admins (toute l'équipe).
        $followUps = $isAdmin || $user->isCommunityManager()
            ? $this->validationFollowUp->find($isAdmin ? null : $user->getId())
            : ['upcoming' => [], 'overdue' => []];

        return $this->render('dashboard/index.html.twig', [
            'followUps' => array_slice($followUps['upcoming'], 0, self::FOLLOW_UPS),
            'followUpCount' => count($followUps['upcoming']),
            'overdueCount' => count($followUps['overdue']),
            'followUpScope' => $isAdmin ? 'tous' : $user->getId(),
            'userDisplayName' => $user->getName() ?? $user->getUserIdentifier(),
            'todos' => $this->todos($user, $isAdmin, $myClients),
            'quickClients' => $this->busiestClients($myClients !== [] && !$isAdmin ? $myClients : $clients),
            'clientCount' => count($clients),
            'videosInProgress' => $this->count(true, ['Montage à faire', 'Sous-titres à faire', 'Sous-titres à valider', 'À valider (CM)', 'À valider (Client)']),
            'postsToValidate' => $this->count(false, ['À valider (post)']),
            'nextWeekCount' => $this->countNextWeek(),
        ]);
    }

    /**
     * @param list<Client> $myClients
     *
     * @return list<array{label: string, count: int, scope: string, tone: string, url: string}>
     */
    private function todos(User $user, bool $isAdmin, array $myClients): array
    {
        $todos = [];
        $byEditor = ['editors' => [$user->getId()]];
        $byClient = ['clients' => array_map(static fn (Client $c): ?int => $c->getId(), $myClients)];

        if ($isAdmin || $user->isEditor()) {
            $todos[] = $this->todo('Montages à faire', 'Montage à faire', 'orange', $isAdmin ? [] : $byEditor, $isAdmin ? 'toute l\'équipe' : 'pour moi');
        }

        // Une CM sans client attitré voit tout, comme un admin.
        $cmScoped = !$isAdmin && $myClients !== [];
        if ($isAdmin || $user->isCommunityManager()) {
            $filters = $cmScoped ? $byClient : [];
            $scope = $cmScoped ? 'mes clients' : 'tous les clients';
            $todos[] = $this->todo('Sous-titres à relire', 'Sous-titres à valider', 'violet', $filters, $scope);
            $todos[] = $this->todo('À valider (CM)', 'À valider (CM)', 'blue', $filters, $scope);
            $todos[] = $this->todo('Chez le client', 'À valider (Client)', 'green', $filters, $scope);
        }

        [$filters, $scope] = match (true) {
            $cmScoped => [$byClient, 'mes clients'],
            !$isAdmin && $user->isEditor() && !$user->isCommunityManager() => [$byEditor, 'pour moi'],
            default => [[], 'tous les clients'],
        };
        $todos[] = [
            'label' => 'Vidéos en retard',
            'count' => $this->count(true, null, $filters, true),
            'scope' => $scope,
            'tone' => 'red',
            'url' => $this->generateUrl('app_videos_index', $filters + ['retard' => 1, 'sort' => 'date', 'dir' => 'asc']),
        ];

        return $todos;
    }

    /**
     * @param array{editors?: list<?int>, clients?: list<?int>} $filters
     *
     * @return array{label: string, count: int, scope: string, tone: string, url: string}
     */
    private function todo(string $label, string $statusName, string $tone, array $filters, string $scope): array
    {
        $status = $this->statusRepository->findOneByName($statusName);

        return [
            'label' => $label,
            'count' => $this->count(true, [$statusName], $filters),
            'scope' => $scope,
            'tone' => $tone,
            'url' => $this->generateUrl('app_videos_index', $filters + [
                'statuses' => $status instanceof Status ? [$status->getId()] : [],
                'sort' => 'date',
                'dir' => 'asc',
            ]),
        ];
    }

    /**
     * @param list<string>|null                                 $statusNames
     * @param array{editors?: list<?int>, clients?: list<?int>} $filters
     */
    private function count(bool $video, ?array $statusNames, array $filters = [], bool $late = false): int
    {
        $qb = $this->contentRepository->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->join('c.format', 'f')
            ->andWhere($video ? 'LOWER(f.name) IN (:video)' : 'LOWER(f.name) NOT IN (:video)')
            ->setParameter('video', ['vidéo', 'video']);
        if ($statusNames !== null) {
            $qb->join('c.status', 's')->andWhere('s.name IN (:statusNames)')->setParameter('statusNames', $statusNames);
        }
        if (isset($filters['editors'])) {
            $qb->andWhere('c.videoEditor IN (:editors)')->setParameter('editors', $filters['editors']);
        }
        if (isset($filters['clients'])) {
            $qb->andWhere('c.client IN (:clients)')->setParameter('clients', $filters['clients']);
        }
        if ($late) {
            $this->contentRepository->restrictToLate($qb);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function countNextWeek(): int
    {
        $today = new \DateTimeImmutable('today');

        return (int) $this->contentRepository->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.scheduledDate BETWEEN :from AND :to')
            ->setParameter('from', $today)
            ->setParameter('to', $today->modify('+6 days'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Clients avec le plus de contenus en cours : accès direct depuis la brique Clients.
     *
     * @param list<Client> $clients
     *
     * @return list<Client>
     */
    private function busiestClients(array $clients): array
    {
        $rows = $this->contentRepository->createQueryBuilder('c')
            ->select('IDENTITY(c.client) AS clientId, COUNT(c.id) AS n')
            ->join('c.status', 's')
            ->andWhere('s.name NOT IN (:done)')
            ->setParameter('done', ['Programmée', 'Publiée'])
            ->groupBy('c.client')
            ->getQuery()
            ->getArrayResult();
        $load = array_column($rows, 'n', 'clientId');

        usort($clients, static fn (Client $a, Client $b): int => ($load[$b->getId()] ?? 0) <=> ($load[$a->getId()] ?? 0));

        return array_slice($clients, 0, self::QUICK_CLIENTS);
    }
}
