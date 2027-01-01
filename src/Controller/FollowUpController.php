<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\ContentRepository;
use App\Service\ValidationFollowUp;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « À relancer », par CM : validations urgentes, et dates dépassées à confirmer comme publiées.
 */
class FollowUpController extends AbstractController
{
    public function __construct(private readonly ValidationFollowUp $followUp)
    {
    }

    #[Route('/a-relancer', name: 'app_follow_up', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $all = $this->followUp->find();

        $managers = [];
        foreach ([...$all['upcoming'], ...$all['overdue']] as $row) {
            $key = $row['cmId'] ?? 0;
            $managers[$key] ??= ['id' => $key, 'name' => $row['cmName'] ?? 'Sans CM', 'count' => 0];
            ++$managers[$key]['count'];
        }
        uasort($managers, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcoll($a['name'], $b['name']));

        $user = $this->getUser();
        // Une CM arrive sur sa propre liste ; les admins et les autres sur toute l'équipe.
        $default = $user instanceof User && !$this->isGranted(User::ROLE_ADMIN) && isset($managers[$user->getId()]) ? (string) $user->getId() : 'tous';
        $selected = $request->query->getString('cm', $default);
        $keep = ctype_digit($selected)
            ? static fn (array $row): bool => ($row['cmId'] ?? 0) === (int) $selected
            : static fn (): bool => true;

        return $this->render('follow_up/index.html.twig', [
            'managers' => $managers,
            'selected' => $selected,
            'total' => count($all['upcoming']) + count($all['overdue']),
            'upcoming' => $this->byClient(array_filter($all['upcoming'], $keep)),
            'overdue' => $this->byClient(array_filter($all['overdue'], $keep)),
            'canConfirm' => $this->canConfirm(),
            'signature' => $user instanceof User ? explode(' ', (string) $user->getName())[0] : '',
        ]);
    }

    #[Route('/a-relancer/publies', name: 'app_follow_up_published', methods: ['POST'])]
    public function published(Request $request, ContentRepository $contentRepository): Response
    {
        if (!$this->canConfirm()) {
            throw $this->createAccessDeniedException();
        }

        $cm = $request->request->getString('cm');
        $back = $this->redirectToRoute('app_follow_up', ctype_digit($cm) || $cm === 'tous' ? ['cm' => $cm] : []);
        if (!$this->isCsrfTokenValid('follow_up_published', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide. Rechargez la page.');

            return $back;
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $request->request->all('ids')))));
        if ($ids === []) {
            $this->addFlash('error', 'Coche d’abord les contenus déjà publiés.');

            return $back;
        }

        $done = 0;
        foreach ($contentRepository->findBy(['id' => $ids]) as $content) {
            $done += (int) $this->followUp->markPublished($content, 'confirmé déjà publié (page À relancer)');
        }
        $this->addFlash('success', sprintf($done > 1 ? '%d contenus passés en « Publiée ».' : '%d contenu passé en « Publiée ».', $done));

        return $back;
    }

    private function canConfirm(): bool
    {
        $user = $this->getUser();

        return $user instanceof User && ($this->isGranted(User::ROLE_ADMIN) || $user->isCommunityManager());
    }

    /**
     * @param array<array<string, mixed>> $rows
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function byClient(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['client']][] = $row;
        }

        return $groups;
    }
}
