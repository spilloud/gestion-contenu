<?php

namespace App\Controller\Api;

use App\Entity\Content;
use App\Repository\ContentRepository;
use App\Service\AiApiAccessChecker;
use App\Service\ContentWorkflowService;
use App\Service\DerushService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Écriture Lucy : sous-titres automatiques prêts (jeton d'écriture).
 * Pose le lien SubMagic et passe « Sous-titres à faire » → « Sous-titres à valider »
 * par le même circuit que le bouton de la fiche (journal + tâche Asana « Relecture de sous-titres »).
 */
#[Route('/api/ai')]
class AiSubtitlesController extends AbstractController
{
    private const ACTOR = 'Lucy (API)';
    private const FROM_STATUS = 'Sous-titres à faire';
    private const TO_STATUS = 'Sous-titres à valider';

    public function __construct(
        private readonly AiApiAccessChecker $aiApiAccessChecker,
        private readonly ContentRepository $contentRepository,
        private readonly DerushService $derushService,
        private readonly ContentWorkflowService $contentWorkflowService,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/contents/{id}/subtitles', name: 'app_api_ai_subtitles', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function subtitles(int $id, Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validateWrite($request)) {
            return $response;
        }

        try {
            $data = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(422, 'Corps JSON invalide.');
        }
        if (!is_array($data)) {
            return $this->error(422, 'Le corps doit être un objet JSON.');
        }

        $url = $data['submagicUrl'] ?? null;
        $url = is_string($url) ? trim($url) : null;
        if ($url === null || $url === '' || mb_strlen($url) > 2000 || !preg_match('#^https?://\S+$#i', $url)) {
            return $this->error(422, 'submagicUrl : lien http(s) obligatoire.');
        }
        if (array_key_exists('status', $data) && $data['status'] !== self::TO_STATUS) {
            return $this->error(422, sprintf('status : seule valeur acceptée « %s » (ou champ absent).', self::TO_STATUS));
        }
        $dryRun = $data['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return $this->error(422, 'dryRun : true ou false.');
        }

        $content = $this->contentRepository->find($id);
        if (!$content instanceof Content) {
            return $this->error(404, 'Contenu introuvable.');
        }
        if ($content->getFormat()?->getId() !== $this->derushService->findVideoFormat()->getId()) {
            return $this->error(422, 'Ce contenu n\'est pas une vidéo.');
        }

        $previousStatus = $content->getStatus()?->getName();
        $previousUrl = $content->getVideoSubmagicUrl();
        $hadUrl = $previousUrl !== null && trim($previousUrl) !== '';

        if ($previousStatus !== self::FROM_STATUS) {
            return new JsonResponse([
                'ok' => false,
                'error' => sprintf('La vidéo n\'est pas en « %s » (statut actuel : « %s ») : rien n\'a été modifié.', self::FROM_STATUS, $previousStatus ?? '—'),
                'id' => $content->getId(),
                'title' => $content->getTitle(),
                'previousStatus' => $previousStatus,
                'hadUrl' => $hadUrl,
            ], 409);
        }

        if (!$dryRun) {
            $content->setVideoSubmagicUrl($url);
            $result = $this->contentWorkflowService->applyTransition($content, 'subtitles_ready', false, null, self::ACTOR);
            if (!$result['ok']) {
                return $this->error(500, $result['message'] ?? 'Changement de statut impossible.');
            }
            $this->logger->info('API AI : sous-titres SubMagic posés par Lucy.', [
                'contentId' => $content->getId(),
                'hadUrl' => $hadUrl,
                'asanaSubtitlesTaskGid' => $content->getAsanaSubtitlesTaskGid(),
            ]);
        }

        return new JsonResponse([
            'ok' => true,
            'dryRun' => $dryRun,
            'id' => $content->getId(),
            'title' => $content->getTitle(),
            'client' => ['id' => $content->getClient()?->getId(), 'name' => $content->getClient()?->getName()],
            'hadUrl' => $hadUrl,
            'urlChanged' => $previousUrl !== $url,
            'previousStatus' => $previousStatus,
            'status' => $dryRun ? $previousStatus : $content->getStatus()?->getName(),
            'asanaSubtitlesTaskGid' => $content->getAsanaSubtitlesTaskGid(),
        ]);
    }

    private function error(int $code, string $message): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $code);
    }
}
