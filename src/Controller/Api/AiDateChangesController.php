<?php

namespace App\Controller\Api;

use App\Entity\ContentActionLog;
use App\Repository\ContentActionLogRepository;
use App\Service\AiApiAccessChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Déplacements de dates de publication (jeton de lecture). Ils ne sont pas affichés dans le journal
 * des fiches : l'équipe les demande à Lucy quand il y a besoin.
 */
#[Route('/api/ai')]
final class AiDateChangesController extends AbstractController
{
    private const MAX_DAYS = 366;
    private const LIMIT = 500;

    #[Route('/date-changes', name: 'app_api_ai_date_changes', methods: ['GET'])]
    public function __invoke(Request $request, AiApiAccessChecker $checker, ContentActionLogRepository $logs): JsonResponse
    {
        if ($response = $checker->validate($request)) {
            return $response;
        }

        $contentId = (int) $request->query->get('contentId', 0);
        $days = max(1, min(self::MAX_DAYS, (int) $request->query->get('days', $contentId > 0 ? self::MAX_DAYS : 30)));

        $rows = array_map(static fn (ContentActionLog $log): array => [
            'contentId' => $log->getContent()?->getId(),
            'title' => $log->getContent()?->getTitle(),
            'client' => $log->getContent()?->getClient()?->getName(),
            'changedAt' => $log->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'changedBy' => $log->getUser()?->getName(),
            'detail' => $log->getDetail(),
        ], $logs->findDateMoves(new \DateTimeImmutable('-'.$days.' days'), $contentId > 0 ? $contentId : null, self::LIMIT));

        return new JsonResponse(['count' => count($rows), 'limit' => self::LIMIT, 'changes' => $rows]);
    }
}
