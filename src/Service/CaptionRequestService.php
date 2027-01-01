<?php

namespace App\Service;

use App\Entity\Content;
use App\Entity\ContentActionLog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Légende générée par Lucy : le CMS enregistre la demande, Lucy la lit et rédige avec
 * les règles du client. Sa légende arrive directement dans le champ s'il est vide ;
 * sinon elle attend comme proposition : un texte en place n'est jamais écrasé par l'API.
 */
final class CaptionRequestService
{
    public const MAX_BRIEF_LENGTH = 1000;
    public const MAX_CAPTION_LENGTH = 5000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ContentWorkflowService $contentWorkflowService,
        private readonly ContentVisualStorage $visualStorage,
        private readonly ContentFormatHelper $formatHelper,
    ) {
    }

    /** Lucy a besoin d'au moins une matière : texte de la vidéo, brief, visuel, ou vidéo à transcrire. */
    public function hasSource(Content $content): bool
    {
        return trim((string) $content->getVideoPrompterText()) !== ''
            || trim((string) $content->getCaptionBrief()) !== ''
            || $this->visualStorage->path($content) !== null
            || $this->needsTranscript($content);
    }

    /** Vidéo sans texte mais avec un lien : Lucy peut en tirer le transcript. */
    public function needsTranscript(Content $content): bool
    {
        return trim((string) $content->getVideoPrompterText()) === ''
            && $this->formatHelper->isVideoContent($content)
            && $this->transcriptSource($content) !== null;
    }

    /** @return array{type: string, url: string}|null La version la plus aboutie de la vidéo. */
    public function transcriptSource(Content $content): ?array
    {
        $sources = [
            'final' => $content->getVideoFinalUrl(),
            'submagic' => $content->getVideoSubmagicUrl(),
            'rushes' => $content->getVideoRushesUrl(),
        ];
        foreach ($sources as $type => $url) {
            if (trim((string) $url) !== '') {
                return ['type' => $type, 'url' => trim((string) $url)];
            }
        }

        return null;
    }

    public function request(Content $content): void
    {
        $content->setCaptionRequestedAt(new \DateTimeImmutable());
        $content->setCaptionProposal(null);
        $content->setCaptionProposedAt(null);
        $content->setCaptionError(null);
        $this->log($content, 'Légende demandée à Lucy', $this->needsTranscript($content) ? 'Elle transcrit d\'abord la vidéo.' : 'En attente de sa réponse.');
    }

    public function cancel(Content $content): void
    {
        $content->setCaptionRequestedAt(null);
        $this->entityManager->flush();
    }

    public function propose(Content $content, string $caption, string $actor): void
    {
        $content->setCaptionRequestedAt(null);
        $content->setCaptionError(null);
        if (trim((string) $content->getVideoCaption()) === '') {
            $content->setVideoCaption($caption);
            $this->log($content, 'Légende rédigée par Lucy', sprintf("Par : %s\n%d caractères, à relire.", $actor, mb_strlen($caption)));

            return;
        }
        $content->setCaptionProposal($caption);
        $content->setCaptionProposedAt(new \DateTimeImmutable());
        $this->log($content, 'Légende proposée par Lucy', sprintf("Par : %s\n%d caractères, à relire sur la fiche.", $actor, mb_strlen($caption)));
    }

    public function fail(Content $content, string $reason, string $actor): void
    {
        $content->setCaptionRequestedAt(null);
        $content->setCaptionError($reason);
        $this->log($content, 'Lucy n\'a pas pu rédiger la légende', sprintf("Par : %s\n%s", $actor, $reason));
    }

    /**
     * Un texte ou un lien déposé par Lucy pendant que la fiche était ouverte ne doit pas être effacé
     * par l'enregistrement d'une page qui ne l'avait pas encore affiché.
     */
    public function keepUnseenTexts(Content $content, ?string $captionBefore, ?string $prompterBefore, ?string $submagicBefore, Request $request): void
    {
        $same = static fn (?string $a, ?string $b): bool => trim(str_replace("\r\n", "\n", (string) $a)) === trim(str_replace("\r\n", "\n", (string) $b));
        $seen = $request->request->all('_seen');

        if (isset($seen['caption']) && $same($content->getVideoCaption(), $seen['caption']) && !$same($captionBefore, $seen['caption'])) {
            $content->setVideoCaption($captionBefore);
        }
        if (isset($seen['prompter']) && $same($content->getVideoPrompterText(), $seen['prompter']) && !$same($prompterBefore, $seen['prompter'])) {
            $content->setVideoPrompterText($prompterBefore);
        }
        if (isset($seen['submagic']) && $same($content->getVideoSubmagicUrl(), $seen['submagic']) && !$same($submagicBefore, $seen['submagic'])) {
            $content->setVideoSubmagicUrl($submagicBefore);
        }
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

    /** @return array<string, string|bool|null> */
    public function state(Content $content): array
    {
        return [
            'state' => $content->getCaptionRequestedAt() !== null ? 'pending' : ($content->getCaptionProposal() !== null ? 'proposed' : 'idle'),
            'requestedAt' => $content->getCaptionRequestedAt()?->format(\DateTimeInterface::ATOM),
            'proposal' => $content->getCaptionProposal(),
            'error' => $content->getCaptionError(),
            'caption' => $content->getVideoCaption(),
            'prompterText' => $content->getVideoPrompterText(),
            'needsTranscript' => $this->needsTranscript($content),
        ];
    }

    private function log(Content $content, string $label, string $detail): void
    {
        $content->setUpdatedAt(new \DateTimeImmutable());
        $this->contentWorkflowService->logFieldChange($content, ContentActionLog::TYPE_CAPTION, $label, $detail);
    }
}
