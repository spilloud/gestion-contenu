<?php

namespace App\Controller\Api;

use App\Entity\Content;
use App\Repository\ContentRepository;
use App\Service\AiApiAccessChecker;
use App\Service\CaptionRequestService;
use App\Service\ContentVisualStorage;
use App\Service\PublishingSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Légendes demandées depuis la fiche. Lucy lit la file (jeton de lecture), rédige avec
 * les règles du client qu'elle détient, puis dépose la légende (jeton d'écriture).
 */
#[Route('/api/ai')]
class AiCaptionController extends AbstractController
{
    private const ACTOR = 'Lucy (API)';

    public function __construct(
        private readonly AiApiAccessChecker $aiApiAccessChecker,
        private readonly ContentRepository $contentRepository,
        private readonly CaptionRequestService $captionRequests,
        private readonly ContentVisualStorage $visualStorage,
    ) {
    }

    #[Route('/caption-requests', name: 'app_api_ai_caption_requests', methods: ['GET'])]
    public function requests(Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validate($request)) {
            return $response;
        }

        $rows = array_map(fn (Content $c): array => $this->serialize($c), $this->contentRepository->findCaptionRequests());

        return new JsonResponse(['count' => count($rows), 'requests' => $rows]);
    }

    /** Vidéos sans texte dont un lien permet de tirer le transcript, les plus abouties d'abord. */
    #[Route('/transcript-queue', name: 'app_api_ai_transcript_queue', methods: ['GET'])]
    public function transcriptQueue(Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validate($request)) {
            return $response;
        }

        $rows = [];
        foreach ($this->contentRepository->findVideosWithoutText() as $c) {
            if (!$this->captionRequests->needsTranscript($c)) {
                continue;
            }
            $rows[] = [
                'id' => $c->getId(),
                'title' => $c->getTitle(),
                'client' => ['id' => $c->getClient()?->getId(), 'name' => $c->getClient()?->getName()],
                'status' => $c->getStatus()?->getName(),
                'scheduledDate' => $c->getScheduledDate()?->format('Y-m-d'),
                'source' => $this->captionRequests->transcriptSource($c),
            ];
        }

        return new JsonResponse(['count' => count($rows), 'videos' => $rows]);
    }

    #[Route('/contents/{id}/visual', name: 'app_api_ai_visual', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function visual(int $id, Request $request): Response
    {
        if ($response = $this->aiApiAccessChecker->validate($request)) {
            return $response;
        }

        $content = $this->contentRepository->find($id);
        $path = $content instanceof Content ? $this->visualStorage->path($content) : null;

        return $path === null ? $this->error(404, 'Aucun visuel pour ce contenu.') : new BinaryFileResponse($path);
    }

    #[Route('/contents/{id}/caption', name: 'app_api_ai_caption', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function caption(int $id, Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validateWrite($request)) {
            return $response;
        }

        try {
            $data = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(422, 'Corps JSON invalide.');
        }
        $failure = is_array($data) && is_string($data['error'] ?? null) ? mb_substr(trim($data['error']), 0, 400) : '';
        $caption = is_array($data) && is_string($data['caption'] ?? null) ? trim(str_replace("\r\n", "\n", $data['caption'])) : '';
        if (($caption === '') === ($failure === '') || mb_strlen($caption) > CaptionRequestService::MAX_CAPTION_LENGTH) {
            return $this->error(422, sprintf('caption : texte brut (%d caractères max), ou error : motif si la légende est impossible.', CaptionRequestService::MAX_CAPTION_LENGTH));
        }
        $dryRun = $data['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return $this->error(422, 'dryRun : true ou false.');
        }

        $content = $this->contentRepository->find($id);
        if (!$content instanceof Content) {
            return $this->error(404, 'Contenu introuvable.');
        }
        if ($content->getCaptionRequestedAt() === null) {
            return $this->error(409, 'Aucune légende demandée pour ce contenu (demande annulée ou déjà traitée) : rien n\'a été modifié.');
        }

        if (!$dryRun) {
            $failure !== ''
                ? $this->captionRequests->fail($content, $failure, self::ACTOR)
                : $this->captionRequests->propose($content, $caption, self::ACTOR);
        }

        return new JsonResponse([
            'ok' => true,
            'dryRun' => $dryRun,
            'id' => $content->getId(),
            'title' => $content->getTitle(),
            'client' => ['id' => $content->getClient()?->getId(), 'name' => $content->getClient()?->getName()],
            'length' => mb_strlen($caption),
            'state' => $this->captionRequests->state($content)['state'],
        ]);
    }

    /** @return array<string, mixed> */
    private function serialize(Content $c): array
    {
        $client = $c->getClient();
        $settings = $client !== null ? PublishingSettings::forClient($client) : PublishingSettings::defaults();

        return [
            'id' => $c->getId(),
            'title' => $c->getTitle(),
            'client' => ['id' => $client?->getId(), 'name' => $client?->getName()],
            'format' => $c->getFormat()?->getName(),
            'scheduledDate' => $c->getScheduledDate()?->format('Y-m-d'),
            'requestedAt' => $c->getCaptionRequestedAt()?->format(\DateTimeInterface::ATOM),
            'brief' => $c->getCaptionBrief(),
            'prompterText' => $c->getVideoPrompterText(),
            'currentCaption' => $c->getVideoCaption(),
            'visualUrl' => $this->visualStorage->path($c) !== null
                ? $this->generateUrl('app_api_ai_visual', ['id' => $c->getId()], UrlGeneratorInterface::ABSOLUTE_URL)
                : null,
            'needsTranscript' => $this->captionRequests->needsTranscript($c),
            'source' => $this->captionRequests->transcriptSource($c),
            'submagicUrl' => $c->getVideoSubmagicUrl(),
            'networks' => array_keys(array_filter($settings['networks'])),
            // Ajoutés à la publication : à ne pas répéter dans la légende.
            'captionFooter' => $settings['common']['captionFooter'],
            'hashtags' => $settings['common']['hashtags'],
        ];
    }

    private function error(int $code, string $message): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $code);
    }
}
