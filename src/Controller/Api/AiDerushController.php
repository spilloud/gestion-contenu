<?php

namespace App\Controller\Api;

use App\Repository\ClientRepository;
use App\Service\AiApiAccessChecker;
use App\Service\DerushService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Seule route d'ÉCRITURE de Lucy : faire un dérush (créer des vidéos pour un client).
 * Jeton d'écriture séparé (Admin → Intégration API) + même liste d'IP que l'export.
 * Même logique que la page Dérush (DerushService) : statuts, tâches Asana montage et suivi CM.
 */
#[Route('/api/ai')]
class AiDerushController extends AbstractController
{
    private const MAX_VIDEOS = 30;
    private const DUPLICATE_WINDOW_MINUTES = 30;
    private const ACTOR = 'Lucy (API)';
    public const MAX_PROMPTER_LENGTH = 50000;

    public function __construct(
        private readonly AiApiAccessChecker $aiApiAccessChecker,
        private readonly ClientRepository $clientRepository,
        private readonly DerushService $derushService,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/derush', name: 'app_api_ai_derush', methods: ['POST'])]
    public function derush(Request $request): JsonResponse
    {
        if ($response = $this->aiApiAccessChecker->validateWrite($request)) {
            return $response;
        }

        try {
            $data = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error('Corps JSON invalide.');
        }
        if (!is_array($data)) {
            return $this->error('Le corps doit être un objet JSON.');
        }

        $errors = [];

        $clientId = $data['clientId'] ?? null;
        $client = is_int($clientId) || (is_string($clientId) && ctype_digit($clientId))
            ? $this->clientRepository->find((int) $clientId)
            : null;
        if ($client === null) {
            $errors[] = 'clientId : client introuvable (prendre l\'id dans reference.clients de l\'export).';
        } elseif ($client->isArchived()) {
            $errors[] = 'clientId : ce client est archivé.';
        }

        $rushesUrl = $data['rushesUrl'] ?? null;
        if ($rushesUrl !== null && $rushesUrl !== '') {
            if (!is_string($rushesUrl) || !preg_match('#^https?://\S+$#i', trim($rushesUrl)) || mb_strlen($rushesUrl) > 2000) {
                $errors[] = 'rushesUrl : lien http(s) attendu.';
            }
            $rushesUrl = is_string($rushesUrl) ? trim($rushesUrl) : null;
        } else {
            $rushesUrl = null;
        }

        $alreadyEdited = $data['alreadyEdited'] ?? false;
        $dryRun = $data['dryRun'] ?? false;
        if (!is_bool($alreadyEdited)) {
            $errors[] = 'alreadyEdited : true ou false.';
        }
        if (!is_bool($dryRun)) {
            $errors[] = 'dryRun : true ou false.';
        }

        $videos = $data['videos'] ?? [];
        $rows = [];
        if (!is_array($videos) || !array_is_list($videos)) {
            $errors[] = 'videos : liste attendue.';
        } elseif (count($videos) > self::MAX_VIDEOS) {
            $errors[] = sprintf('videos : %d vidéos maximum par demande.', self::MAX_VIDEOS);
        } else {
            foreach ($videos as $i => $v) {
                $title = is_array($v) && is_string($v['title'] ?? null) ? trim($v['title']) : '';
                if ($title === '' || mb_strlen($title) > 255) {
                    $errors[] = sprintf('videos[%d].title : texte obligatoire (255 caractères max).', $i);
                    continue;
                }
                $hasSubtitles = $v['hasSubtitles'] ?? false;
                if (!is_bool($hasSubtitles)) {
                    $errors[] = sprintf('videos[%d].hasSubtitles : true ou false.', $i);
                    continue;
                }
                $date = $v['date'] ?? null;
                if ($date !== null && (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || \DateTimeImmutable::createFromFormat('!Y-m-d', $date) === false)) {
                    $errors[] = sprintf('videos[%d].date : format AAAA-MM-JJ.', $i);
                    continue;
                }
                $prompterText = $v['prompterText'] ?? null;
                if ($prompterText !== null && (!is_string($prompterText) || mb_strlen($prompterText) > self::MAX_PROMPTER_LENGTH)) {
                    $errors[] = sprintf('videos[%d].prompterText : texte (%d caractères max).', $i, self::MAX_PROMPTER_LENGTH);
                    continue;
                }
                $rows[] = ['title' => $title, 'has_subtitles' => $hasSubtitles ? '1' : '0', 'date' => $date, 'prompter_text' => $prompterText];
            }
        }

        $plannedIds = $data['plannedIds'] ?? [];
        if (!is_array($plannedIds) || array_filter($plannedIds, static fn ($id): bool => !is_int($id) || $id <= 0) !== []) {
            $errors[] = 'plannedIds : liste d\'id entiers.';
            $plannedIds = [];
        } elseif ($alreadyEdited === true && $plannedIds !== []) {
            $errors[] = 'plannedIds : impossible avec alreadyEdited = true.';
        }

        if ($errors === [] && $rows === [] && $plannedIds === []) {
            $errors[] = 'Rien à faire : videos et plannedIds sont vides.';
        }
        if ($errors !== []) {
            return $this->error('Demande refusée, rien n\'a été créé.', $errors);
        }

        $result = $this->derushService->run(
            $client,
            $rows,
            $rushesUrl,
            $alreadyEdited,
            array_values($plannedIds),
            [],
            [
                'source' => 'dérush '.self::ACTOR,
                'actorLabel' => self::ACTOR,
                'dryRun' => $dryRun,
                'duplicateWindowMinutes' => self::DUPLICATE_WINDOW_MINUTES,
            ],
        );

        if (!$dryRun) {
            $this->logger->info('API AI : dérush Lucy.', [
                'clientId' => $client->getId(),
                'created' => array_column($result['created'], 'id'),
                'plannedMoved' => array_column($result['plannedMoved'], 'id'),
                'duplicates' => array_column($result['duplicates'], 'id'),
            ]);
        }

        $didSomething = $result['created'] !== [] || $result['plannedMoved'] !== [];

        return new JsonResponse([
            'ok' => $didSomething || $result['duplicates'] !== [],
            'dryRun' => $dryRun,
            'client' => ['id' => $client->getId(), 'name' => $client->getName()],
            'alreadyEdited' => $alreadyEdited,
            'created' => $result['created'],
            'plannedMoved' => $result['plannedMoved'],
            'duplicates' => $result['duplicates'],
            'skipped' => $result['skipped'],
            'asana' => [
                'montageTasksCreated' => $result['asanaMontageTasks'],
                'cmFollowUpTaskCreated' => $result['cmTaskCreated'],
                'warnings' => array_values(array_filter([
                    $result['cmTaskMissing'] ? 'Tâche de suivi CM non créée (projet Asana du client ou CM Asana manquant).' : null,
                    $result['montageTaskMissing'] ? 'Tâche(s) de montage non créée(s) (projet client, monteur Asana ou API Asana).' : null,
                ])),
            ],
        ], $dryRun ? 200 : ($didSomething ? 201 : 200));
    }

    /**
     * @param list<string> $details
     */
    private function error(string $message, array $details = []): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message, 'details' => $details], 422);
    }
}
