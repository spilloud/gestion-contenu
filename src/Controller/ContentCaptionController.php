<?php

namespace App\Controller;

use App\Entity\Content;
use App\Service\CaptionRequestService;
use App\Service\ContentVisualStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Actions de la fiche (vidéo et post) sur la légende et le visuel, appelées en JavaScript.
 */
#[Route('/contenu/{id}', requirements: ['id' => '\d+'])]
class ContentCaptionController extends AbstractController
{
    private const MAX_PROMPTER_LENGTH = 20000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CaptionRequestService $captionRequests,
        private readonly ContentVisualStorage $visualStorage,
    ) {
    }

    #[Route('/legende', name: 'app_content_caption_state', methods: ['GET'])]
    public function state(Content $content): JsonResponse
    {
        return $this->stateResponse($content);
    }

    #[Route('/legende/{action}', name: 'app_content_caption_action', requirements: ['action' => 'demander|annuler|utiliser|ignorer'], methods: ['POST'])]
    public function action(Content $content, string $action, Request $request): JsonResponse
    {
        if ($error = $this->csrfError($content, $request)) {
            return $error;
        }

        if ($action === 'demander') {
            $brief = trim($request->request->getString('brief'));
            if (mb_strlen($brief) > CaptionRequestService::MAX_BRIEF_LENGTH) {
                return $this->error(sprintf('Les indications sont trop longues (%d caractères maximum).', CaptionRequestService::MAX_BRIEF_LENGTH));
            }
            $content->setCaptionBrief($brief);
            // Présent seulement sur la fiche vidéo : ce qui est tapé part avec la demande, même sans « Enregistrer ».
            if ($request->request->has('prompterText')) {
                $text = $request->request->getString('prompterText');
                if (mb_strlen($text) > self::MAX_PROMPTER_LENGTH) {
                    return $this->error('Le texte de la vidéo est trop long.');
                }
                $content->setVideoPrompterText($text);
            }
            if (!$this->captionRequests->hasSource($content)) {
                return $this->error('Lucy a besoin de matière : ajoute le texte de la vidéo, une phrase d\'indication ou un visuel.');
            }
            $this->captionRequests->request($content);
        } elseif ($action === 'annuler') {
            $this->captionRequests->cancel($content);
        } elseif ($content->getCaptionProposal() === null) {
            return $this->error('Cette proposition n\'est plus disponible. Recharge la page.', 409);
        } elseif ($action === 'utiliser') {
            $this->captionRequests->accept($content);
        } else {
            $this->captionRequests->dismiss($content);
        }

        return $this->stateResponse($content);
    }

    #[Route('/visuel', name: 'app_content_visual', methods: ['GET'])]
    public function visual(Content $content): Response
    {
        $path = $this->visualStorage->path($content);
        if ($path === null) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    #[Route('/visuel', name: 'app_content_visual_upload', methods: ['POST'])]
    public function upload(Content $content, Request $request): JsonResponse
    {
        if ($error = $this->csrfError($content, $request)) {
            return $error;
        }
        $file = $request->files->get('visual');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->error('Image non reçue ou trop lourde (2 Mo maximum).');
        }

        try {
            $this->visualStorage->store($content, $file->getContent());
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }
        $content->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        return new JsonResponse(['ok' => true, 'url' => $this->visualUrl($content)]);
    }

    #[Route('/visuel/retirer', name: 'app_content_visual_remove', methods: ['POST'])]
    public function removeVisual(Content $content, Request $request): JsonResponse
    {
        if ($error = $this->csrfError($content, $request)) {
            return $error;
        }
        $this->visualStorage->remove($content);
        $content->setUpdatedAt(new \DateTimeImmutable());
        $this->entityManager->flush();

        return new JsonResponse(['ok' => true]);
    }

    private function stateResponse(Content $content): JsonResponse
    {
        $response = new JsonResponse(['ok' => true, 'caption' => $content->getVideoCaption()] + $this->captionRequests->state($content));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function visualUrl(Content $content): string
    {
        return $this->generateUrl('app_content_visual', ['id' => $content->getId(), 'v' => $content->getVisualFilename()]);
    }

    private function csrfError(Content $content, Request $request): ?JsonResponse
    {
        return $this->isCsrfTokenValid('caption'.$content->getId(), $request->request->getString('_token'))
            ? null
            : $this->error('Session expirée. Recharge la page puis réessaie.', 403);
    }

    private function error(string $message, int $code = 422): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $code);
    }
}
