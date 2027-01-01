<?php

namespace App\Entity;

use App\Repository\ContentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

#[ORM\Entity(repositoryClass: ContentRepository::class)]
#[ORM\Table(name: 'content')]
class Content
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?\DateTimeInterface $scheduledDate = null;

    /** Heure de publication (choisie dans la zone Metricool, 08:00 par défaut). */
    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $scheduledTime = null;

    /** Date à laquelle la CM a cliqué « Envoyer dans Metricool ». Lucy ne pousse que ces contenus. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $metricoolApprovedAt = null;

    #[ORM\ManyToOne(inversedBy: 'contents')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Client $client = null;

    #[ORM\ManyToOne(inversedBy: 'contents')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Format $format = null;

    #[ORM\ManyToOne(inversedBy: 'contents')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Status $status = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    // ---- Video-specific fields (nullable to avoid breaking existing content) ----
    #[ORM\Column(nullable: true)]
    private ?bool $videoHasSubtitles = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $videoEditor = null;

    /** CM pour cette vidéo (sinon CM du client) — utilisateur ROLE_CM. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'video_cm_user_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $videoCommunityManager = null;

    /** @deprecated Conservé en base — utiliser videoCommunityManager. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'video_subtitles_reviewer_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $videoSubtitlesReviewer = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $videoRushesUrl = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $videoEditUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $videoEditFilename = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $videoSubmagicUrl = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $videoFinalUrl = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $videoFinalFilename = null;

    #[ORM\Column(length: 2048, nullable: true)]
    private ?string $videoThumbnailUrl = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $videoCaption = null;

    /** De quoi parle le contenu, en une phrase : sert de base à la légende de Lucy. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $captionBrief = null;

    /** Non nul = légende demandée à Lucy, pas encore reçue. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $captionRequestedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $captionProposal = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $captionProposedAt = null;

    /** Pourquoi Lucy n'a pas pu rédiger (effacé à la demande suivante). */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $captionError = null;

    /** Dernier contrôle de Lucy dans Metricool : published, unsure ou not_found. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $publicationCheck = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publicationCheckedAt = null;

    /** Lien du post retrouvé. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $publicationUrl = null;

    /** Nom du fichier dans var/uploads/visuals. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $visualFilename = null;

    /** Texte du prompteur (script lu au tournage) : aide à attribuer les prises et à générer les sous-titres. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $videoPrompterText = null;

    #[ORM\Column(length: 32, nullable: true, unique: true)]
    private ?string $asanaTaskGid = null;

    #[ORM\Column(length: 32, nullable: true, unique: true)]
    private ?string $asanaSubtitlesTaskGid = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $asanaMontageDueOn = null;

    /** Horodatage du dernier push échéance montage Lucy → Asana (évite d’écraser une modif CM). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $asanaMontageDueOnLastPushedAt = null;

    /**
     * @var Collection<int, ContentComment>
     */
    #[ORM\OneToMany(targetEntity: ContentComment::class, mappedBy: 'content', orphanRemoval: true, cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $comments;

    /**
     * @var Collection<int, ContentActionLog>
     */
    #[ORM\OneToMany(targetEntity: ContentActionLog::class, mappedBy: 'content', orphanRemoval: true, cascade: ['persist', 'remove'])]
    #[ORM\OrderBy(['createdAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $actionLogs;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;

    /** Catégorie dans une campagne (vue planning) — indépendante du format. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'campaign_category_id', nullable: true, onDelete: 'SET NULL')]
    private ?CampaignCategory $campaignCategory = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->comments = new ArrayCollection();
        $this->actionLogs = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getScheduledDate(): ?\DateTimeInterface
    {
        return $this->scheduledDate;
    }

    public function setScheduledDate(?\DateTimeInterface $scheduledDate): static
    {
        $this->scheduledDate = $scheduledDate;

        return $this;
    }

    public function getScheduledTime(): ?\DateTimeImmutable
    {
        return $this->scheduledTime;
    }

    public function setScheduledTime(?\DateTimeImmutable $scheduledTime): static
    {
        $this->scheduledTime = $scheduledTime;

        return $this;
    }

    public function getMetricoolApprovedAt(): ?\DateTimeImmutable
    {
        return $this->metricoolApprovedAt;
    }

    public function setMetricoolApprovedAt(?\DateTimeImmutable $metricoolApprovedAt): static
    {
        $this->metricoolApprovedAt = $metricoolApprovedAt;

        return $this;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(?Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function getFormat(): ?Format
    {
        return $this->format;
    }

    public function setFormat(?Format $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function getStatus(): ?Status
    {
        return $this->status;
    }

    public function setStatus(?Status $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    public function getVideoHasSubtitles(): ?bool
    {
        return $this->videoHasSubtitles;
    }

    public function setVideoHasSubtitles(?bool $videoHasSubtitles): static
    {
        $this->videoHasSubtitles = $videoHasSubtitles;

        return $this;
    }

    public function getVideoEditor(): ?User
    {
        return $this->videoEditor;
    }

    public function setVideoEditor(?User $videoEditor): static
    {
        $this->videoEditor = $videoEditor;

        return $this;
    }

    public function getVideoCommunityManager(): ?User
    {
        return $this->videoCommunityManager;
    }

    public function setVideoCommunityManager(?User $videoCommunityManager): static
    {
        $this->videoCommunityManager = $videoCommunityManager;

        return $this;
    }

    public function getVideoSubtitlesReviewer(): ?User
    {
        return $this->videoSubtitlesReviewer;
    }

    public function setVideoSubtitlesReviewer(?User $videoSubtitlesReviewer): static
    {
        $this->videoSubtitlesReviewer = $videoSubtitlesReviewer;

        return $this;
    }

    public function getVideoRushesUrl(): ?string
    {
        return $this->videoRushesUrl;
    }

    public function setVideoRushesUrl(?string $videoRushesUrl): static
    {
        $this->videoRushesUrl = $videoRushesUrl;

        return $this;
    }

    public function getVideoEditUrl(): ?string
    {
        return $this->videoEditUrl;
    }

    public function setVideoEditUrl(?string $videoEditUrl): static
    {
        $this->videoEditUrl = $videoEditUrl;

        return $this;
    }

    public function getVideoEditFilename(): ?string
    {
        return $this->videoEditFilename;
    }

    public function setVideoEditFilename(?string $videoEditFilename): static
    {
        $this->videoEditFilename = $videoEditFilename;

        return $this;
    }

    public function getVideoSubmagicUrl(): ?string
    {
        return $this->videoSubmagicUrl;
    }

    public function setVideoSubmagicUrl(?string $videoSubmagicUrl): static
    {
        $this->videoSubmagicUrl = $videoSubmagicUrl;

        return $this;
    }

    public function getVideoFinalUrl(): ?string
    {
        return $this->videoFinalUrl;
    }

    public function setVideoFinalUrl(?string $videoFinalUrl): static
    {
        $this->videoFinalUrl = $videoFinalUrl;

        return $this;
    }

    public function getVideoFinalFilename(): ?string
    {
        return $this->videoFinalFilename;
    }

    public function setVideoFinalFilename(?string $videoFinalFilename): static
    {
        $this->videoFinalFilename = $videoFinalFilename;

        return $this;
    }

    public function getVideoThumbnailUrl(): ?string
    {
        return $this->videoThumbnailUrl;
    }

    public function setVideoThumbnailUrl(?string $videoThumbnailUrl): static
    {
        $this->videoThumbnailUrl = $videoThumbnailUrl;

        return $this;
    }

    public function getVideoCaption(): ?string
    {
        return $this->videoCaption;
    }

    public function setVideoCaption(?string $videoCaption): static
    {
        $this->videoCaption = $videoCaption;

        return $this;
    }

    public function getCaptionBrief(): ?string
    {
        return $this->captionBrief;
    }

    public function setCaptionBrief(?string $captionBrief): static
    {
        $captionBrief = trim((string) $captionBrief);
        $this->captionBrief = $captionBrief === '' ? null : $captionBrief;

        return $this;
    }

    public function getCaptionRequestedAt(): ?\DateTimeImmutable
    {
        return $this->captionRequestedAt;
    }

    public function setCaptionRequestedAt(?\DateTimeImmutable $captionRequestedAt): static
    {
        $this->captionRequestedAt = $captionRequestedAt;

        return $this;
    }

    public function getCaptionProposal(): ?string
    {
        return $this->captionProposal;
    }

    public function setCaptionProposal(?string $captionProposal): static
    {
        $this->captionProposal = $captionProposal;

        return $this;
    }

    public function getCaptionProposedAt(): ?\DateTimeImmutable
    {
        return $this->captionProposedAt;
    }

    public function setCaptionProposedAt(?\DateTimeImmutable $captionProposedAt): static
    {
        $this->captionProposedAt = $captionProposedAt;

        return $this;
    }

    public function getPublicationCheck(): ?string
    {
        return $this->publicationCheck;
    }

    public function getPublicationCheckedAt(): ?\DateTimeImmutable
    {
        return $this->publicationCheckedAt;
    }

    public function getPublicationUrl(): ?string
    {
        return $this->publicationUrl;
    }

    public function recordPublicationCheck(string $result, ?string $url): static
    {
        $this->publicationCheck = $result;
        $this->publicationCheckedAt = new \DateTimeImmutable();
        $this->publicationUrl = $url;

        return $this;
    }

    public function getCaptionError(): ?string
    {
        return $this->captionError;
    }

    public function setCaptionError(?string $captionError): static
    {
        $this->captionError = $captionError;

        return $this;
    }

    public function getVisualFilename(): ?string
    {
        return $this->visualFilename;
    }

    public function setVisualFilename(?string $visualFilename): static
    {
        $this->visualFilename = $visualFilename;

        return $this;
    }

    public function getVideoPrompterText(): ?string
    {
        return $this->videoPrompterText;
    }

    public function setVideoPrompterText(?string $videoPrompterText): static
    {
        $videoPrompterText = $videoPrompterText === null ? null : trim($videoPrompterText);
        $this->videoPrompterText = $videoPrompterText === '' ? null : $videoPrompterText;

        return $this;
    }

    public function getAsanaTaskGid(): ?string
    {
        return $this->asanaTaskGid;
    }

    public function setAsanaTaskGid(?string $asanaTaskGid): static
    {
        $this->asanaTaskGid = $asanaTaskGid === null ? null : trim($asanaTaskGid);

        return $this;
    }

    public function getAsanaSubtitlesTaskGid(): ?string
    {
        return $this->asanaSubtitlesTaskGid;
    }

    public function setAsanaSubtitlesTaskGid(?string $asanaSubtitlesTaskGid): static
    {
        $this->asanaSubtitlesTaskGid = $asanaSubtitlesTaskGid === null ? null : trim($asanaSubtitlesTaskGid);

        return $this;
    }

    public function getAsanaMontageDueOn(): ?\DateTimeImmutable
    {
        return $this->asanaMontageDueOn;
    }

    public function setAsanaMontageDueOn(?\DateTimeImmutable $asanaMontageDueOn): static
    {
        $this->asanaMontageDueOn = $asanaMontageDueOn;

        return $this;
    }

    public function getAsanaMontageDueOnLastPushedAt(): ?\DateTimeImmutable
    {
        return $this->asanaMontageDueOnLastPushedAt;
    }

    public function setAsanaMontageDueOnLastPushedAt(?\DateTimeImmutable $asanaMontageDueOnLastPushedAt): static
    {
        $this->asanaMontageDueOnLastPushedAt = $asanaMontageDueOnLastPushedAt;

        return $this;
    }

    public function markAsanaMontageDueOnPushedFromLucy(): static
    {
        $this->asanaMontageDueOnLastPushedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * @return Collection<int, ContentComment>
     */
    public function getComments(): Collection
    {
        return $this->comments;
    }

    public function addComment(ContentComment $comment): static
    {
        if (!$this->comments->contains($comment)) {
            $this->comments->add($comment);
            $comment->setContent($this);
        }

        return $this;
    }

    public function removeComment(ContentComment $comment): static
    {
        if ($this->comments->removeElement($comment)) {
            if ($comment->getContent() === $this) {
                $comment->setContent(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, ContentActionLog>
     */
    public function getActionLogs(): Collection
    {
        return $this->actionLogs;
    }

    public function addActionLog(ContentActionLog $actionLog): static
    {
        if (!$this->actionLogs->contains($actionLog)) {
            $this->actionLogs->add($actionLog);
            $actionLog->setContent($this);
        }

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): static
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    public function getCampaignCategory(): ?CampaignCategory
    {
        return $this->campaignCategory;
    }

    public function setCampaignCategory(?CampaignCategory $campaignCategory): static
    {
        $this->campaignCategory = $campaignCategory;

        return $this;
    }
}
