<?php

namespace App\Service;

use App\Entity\Content;
use App\Entity\ContentActionLog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Légende générée par Lucy : le CMS enregistre la demande, Lucy la lit, rédige avec
 * les règles du client et dépose une PROPOSITION. La légende en place n'est remplacée
 * que lorsqu'une personne choisit d'utiliser la proposition.
 */
final class CaptionRequestService
{
    public const MAX_BRIEF_LENGTH = 1000;
    public const MAX_CAPTION_LENGTH = 5000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentWorkflowService $contentWorkflowService,
        private readonly ContentVisualStorage $visualStorage,
    ) {
    }

    /** Lucy a besoin d'au moins une matière : texte de la vidéo, brief ou visuel. */
    public function hasSource(Content $content): bool
    {
        return trim((string) $content->getVideoPrompterText()) !== ''
            || trim((string) $content->getCaptionBrief()) !== ''
            || $this->visualStorage->path($content) !== null;
    }

    public function request(Content $content): void
    {
        $content->setCaptionRequestedAt(new \DateTimeImmutable());
        $content->setCaptionProposal(null);
        $content->setCaptionProposedAt(null);
        $this->log($content, 'Légende demandée à Lucy', 'En attente de sa proposition.');
    }

    public function cancel(Content $content): void
    {
        $content->setCaptionRequestedAt(null);
        $this->entityManager->flush();
    }

    public function propose(Content $content, string $caption, string $actor): void
    {
        $content->setCaptionProposal($caption);
        $content->setCaptionProposedAt(new \DateTimeImmutable());
        $content->setCaptionRequestedAt(null);
        $this->log($content, 'Légende proposée par Lucy', sprintf("Par : %s\n%d caractères, à relire sur la fiche.", $actor, mb_strlen($caption)));
    }

    public function accept(Content $content): void
    {
        $content->setVideoCaption($content->getCaptionProposal());
        $content->setCaptionProposal(null);
        $content->setCaptionProposedAt(null);
        $this->log($content, 'Légende de Lucy utilisée', 'La proposition est devenue la légende du contenu.');
    }

    public function dismiss(Content $content): void
    {
        $content->setCaptionProposal(null);
        $content->setCaptionProposedAt(null);
        $this->entityManager->flush();
    }

    /** @return array{state: string, requestedAt: ?string, proposal: ?string} */
    public function state(Content $content): array
    {
        return [
            'state' => $content->getCaptionRequestedAt() !== null ? 'pending' : ($content->getCaptionProposal() !== null ? 'proposed' : 'idle'),
            'requestedAt' => $content->getCaptionRequestedAt()?->format(\DateTimeInterface::ATOM),
            'proposal' => $content->getCaptionProposal(),
        ];
    }

    private function log(Content $content, string $label, string $detail): void
    {
        $content->setUpdatedAt(new \DateTimeImmutable());
        $this->contentWorkflowService->logFieldChange($content, ContentActionLog::TYPE_CAPTION, $label, $detail);
    }
}
