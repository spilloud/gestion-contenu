<?php

namespace App\Controller;

use App\Repository\ContentRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Recherche du haut de page : clients et contenus. */
#[IsGranted('ROLE_USER')]
final class SearchController extends AbstractController
{
    #[Route('/recherche', name: 'app_search', methods: ['GET'])]
    public function __invoke(Request $request, ContentRepository $contents): JsonResponse
    {
        $query = trim(mb_substr($request->query->getString('q'), 0, 100));
        if (mb_strlen($query) < 2) {
            return new JsonResponse(['clients' => [], 'contents' => []]);
        }

        $clients = array_map(fn (array $row): array => [
            'name' => $row['name'],
            'url' => $this->generateUrl('app_client_show', ['id' => $row['id']]),
        ], $contents->searchClientsByText($query));

        $rows = array_map(fn (array $row): array => [
            'title' => $row['title'],
            'client' => $row['client'],
            'format' => $row['format'],
            'status' => $row['status'],
            'date' => (new \DateTimeImmutable($row['scheduled_date']))->format('d/m/Y'),
            'url' => $this->generateUrl(
                in_array(mb_strtolower(trim($row['format'])), ['vidéo', 'video'], true) ? 'app_video_show' : 'app_content_edit',
                ['id' => $row['id']],
            ),
        ], $contents->searchByText($query));

        return new JsonResponse(['clients' => $clients, 'contents' => $rows]);
    }
}
