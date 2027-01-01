<?php

namespace App\Controller\Api;

use App\Entity\Content;
use App\Entity\ContentActionLog;
use App\Repository\ContentRepository;
use App\Service\AiApiAccessChecker;
use App\Service\ContentWorkflowService;
use App\Service\DerushService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Écriture Lucy : poser le texte du prompteur sur une vidéo existante (jeton d'écriture).
 * Sert à attribuer les prises (monteur auto) et, plus tard, aux sous-titres automatiques.
 */
#[Route('/api/ai')]
class AiPrompterController extends AbstractController
{
    public function __construct(
        private readonly AiApiAccessChecker $aiApiAccessChecker,
        private readonly ContentRepository $contentRepository,
        private readonly DerushService $derushService,
        private readonly ContentWorkflowService $contentWorkflowService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/contents/{id}/prompter-text', name: 'app_api_ai_prompter_text', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function prompterText(int $id, Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validateWrite($request)) {
            return $response;
        }

        try {
            $data = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(422, 'Corps JSON invalide.');
        }
        if (!is_array($data) || !array_key_exists('prompterText', $data)) {
            return $this->error(422, 'Champ « prompterText » obligatoire (texte, ou null pour effacer).');
        }

        $text = $data['prompterText'];
        if ($text !== null && (!is_string($text) || mb_strlen($text) > AiDerushController::MAX_PROMPTER_LENGTH)) {
            return $this->error(422, sprintf('prompterText : texte (%d caractères max) ou null.', AiDerushController::MAX_PROMPTER_LENGTH));
        }
        $dryRun = $data['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return $this->error(422, 'dryRun : true ou false.');
        }
        // Pour un transcript automatique : ne jamais remplacer un texte déjà présent.
        $onlyIfEmpty = $data['onlyIfEmpty'] ?? false;
        if (!is_bool($onlyIfEmpty)) {
            return $this->error(422, 'onlyIfEmpty : true ou false.');
        }

        $content = $this->contentRepository->find($id);
        if (!$content instanceof Content) {
            return $this->error(404, 'Contenu introuvable.');
        }
        if ($content->getFormat()?->getId() !== $this->derushService->findVideoFormat()->getId()) {
            return $this->error(422, 'Ce contenu n\'est pas une vidéo.');
        }

        $before = $content->getVideoPrompterText();
        // Même normalisation que Content::setVideoPrompterText (trim, vide => null).
        $after = $text === null ? null : (trim($text) === '' ? null : trim($text));
        $changed = $before !== $after;
        if ($onlyIfEmpty && $before !== null) {
            return $this->error(409, 'Cette vidéo a déjà un texte : rien n\'a été modifié.');
        }

        if (!$dryRun && $changed) {
            $content->setVideoPrompterText($after);
            $content->setUpdatedAt(new \DateTimeImmutable());
            $this->contentWorkflowService->logFieldChange(
                $content,
                ContentActionLog::TYPE_PROMPTER_TEXT,
                $after === null ? 'Texte du prompteur effacé' : ($before === null ? 'Texte du prompteur ajouté' : 'Texte du prompteur modifié'),
                sprintf("Par : Lucy (API)\n%d caractères", mb_strlen((string) $after)),
                false,
            );
            $this->entityManager->flush();
        }

        return new JsonResponse([
            'ok' => true,
            'dryRun' => $dryRun,
            'id' => $content->getId(),
            'title' => $content->getTitle(),
            'client' => ['id' => $content->getClient()?->getId(), 'name' => $content->getClient()?->getName()],
            'changed' => $changed,
            'hadText' => $before !== null,
            'length' => mb_strlen((string) $after),
        ]);
    }

    private function error(int $code, string $message): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $code);
    }
}
