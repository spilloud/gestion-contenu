<?php

namespace App\Controller\Api;

use App\Entity\Content;
use App\Repository\ContentRepository;
use App\Service\AiApiAccessChecker;
use App\Service\ValidationFollowUp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Contrôle de publication : Lucy lit les contenus dont la date est dépassée (jeton de lecture),
 * les cherche dans Metricool, puis dépose son résultat (jeton d'écriture).
 * « published » passe le contenu en « Publiée » ; les deux autres résultats n'informent que l'équipe.
 */
#[Route('/api/ai')]
class AiPublicationCheckController extends AbstractController
{
    private const ACTOR = 'Lucy (API)';
    private const RESULTS = ['published', 'unsure', 'not_found'];
    private const RECHECK_AFTER_DAYS = 3;

    public function __construct(
        private readonly AiApiAccessChecker $aiApiAccessChecker,
        private readonly ContentRepository $contentRepository,
        private readonly ValidationFollowUp $followUp,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/publication-checks', name: 'app_api_ai_publication_checks', methods: ['GET'])]
    public function queue(Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validate($request)) {
            return $response;
        }

        $recheckBefore = new \DateTimeImmutable('-'.self::RECHECK_AFTER_DAYS.' days');
        $rows = [];
        foreach ($this->followUp->overdueContents() as $c) {
            if ($c->getPublicationCheckedAt() !== null && $c->getPublicationCheckedAt() > $recheckBefore) {
                continue;
            }
            $rows[] = [
                'id' => $c->getId(),
                'title' => $c->getTitle(),
                'client' => ['id' => $c->getClient()?->getId(), 'name' => $c->getClient()?->getName()],
                'format' => $c->getFormat()?->getName(),
                'status' => $c->getStatus()?->getName(),
                'scheduledDate' => $c->getScheduledDate()?->format('Y-m-d'),
                'caption' => $c->getVideoCaption(),
                'prompterText' => $c->getVideoPrompterText(),
                'finalFilename' => $c->getVideoFinalFilename(),
            ];
        }

        return new JsonResponse(['count' => count($rows), 'contents' => $rows]);
    }

    #[Route('/contents/{id}/publication-check', name: 'app_api_ai_publication_check', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function check(int $id, Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validateWrite($request)) {
            return $response;
        }

        $data = json_decode($request->getContent(), true, 8);
        if (!is_array($data)) {
            return $this->error(422, 'Le corps doit être un objet JSON.');
        }
        $result = $data['result'] ?? null;
        if (!in_array($result, self::RESULTS, true)) {
            return $this->error(422, 'result : published, unsure ou not_found.');
        }
        $url = is_string($data['url'] ?? null) ? trim($data['url']) : '';
        if ($url !== '' && (mb_strlen($url) > 2000 || !preg_match('#^https?://\S+$#i', $url))) {
            return $this->error(422, 'url : lien http(s) du post.');
        }
        if ($result === 'published' && $url === '') {
            return $this->error(422, 'url : le lien du post est obligatoire avec « published ». Sans lien, envoyer « unsure ».');
        }
        $dryRun = $data['dryRun'] ?? false;
        if (!is_bool($dryRun)) {
            return $this->error(422, 'dryRun : true ou false.');
        }

        $content = $this->contentRepository->find($id);
        if (!$content instanceof Content) {
            return $this->error(404, 'Contenu introuvable.');
        }
        $previousStatus = $content->getStatus()?->getName();
        if (!$this->followUp->isOverdue($content)) {
            return $this->error(409, sprintf('Ce contenu n\'est pas à contrôler (statut « %s », prévu le %s) : rien n\'a été modifié.', $previousStatus ?? '—', $content->getScheduledDate()?->format('Y-m-d') ?? '—'));
        }

        if (!$dryRun) {
            $content->recordPublicationCheck($result, $url !== '' ? $url : null);
            if ($result === 'published') {
                $this->followUp->markPublished($content, self::ACTOR.', retrouvé dans Metricool : '.$url);
            }
            $this->entityManager->flush();
        }

        return new JsonResponse([
            'ok' => true,
            'dryRun' => $dryRun,
            'id' => $content->getId(),
            'title' => $content->getTitle(),
            'result' => $result,
            'previousStatus' => $previousStatus,
            'status' => $content->getStatus()?->getName(),
        ]);
    }

    private function error(int $code, string $message): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $code);
    }
}
