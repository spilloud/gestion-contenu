<?php

namespace App\Service;

use App\Entity\Content;

/**
 * Quand la date de publication bouge, l'échéance du montage suit en gardant le même écart,
 * pour que l'ordre des tâches du monteur dans Asana reste celui décidé par la CM.
 *
 * L'envoi à Asana est fait par ContentAuditSubscriber (postFlush), qui rend son résultat ici.
 */
final class PublicationDateMover
{
    /** Étapes où le montage (ou la création du post) n'est pas encore terminé. */
    private const OPEN_STATUSES = ['Brouillon (idée)', 'Tournage à prévoir', 'En préparation', 'Montage à faire'];

    public const ASANA_OK = 'ok';
    public const ASANA_FAILED = 'failed';
    public const ASANA_NO_TASK = 'no_task';

    /** @var array<int, array{from: \DateTimeImmutable, to: \DateTimeImmutable, asana: ?string}> */
    private array $shifts = [];

    /**
     * À appeler après setScheduledDate() et avant flush().
     * Ne fait rien si l'échéance a été changée à la main dans le même enregistrement.
     */
    public function followPublication(
        Content $content,
        ?\DateTimeInterface $oldPublication,
        ?\DateTimeInterface $oldDue,
        ?\DateTimeImmutable $today = null,
    ): bool {
        $id = $content->getId();
        $newPublication = $content->getScheduledDate();
        $due = $content->getAsanaMontageDueOn();
        if ($id === null || $oldPublication === null || $newPublication === null || $oldDue === null || $due === null) {
            return false;
        }

        $oldPub = new \DateTimeImmutable($oldPublication->format('Y-m-d'));
        $newPub = new \DateTimeImmutable($newPublication->format('Y-m-d'));
        $from = new \DateTimeImmutable($due->format('Y-m-d'));
        $today = new \DateTimeImmutable(($today ?? new \DateTimeImmutable())->format('Y-m-d'));

        if ($oldPub == $newPub || $newPub < $today || $oldDue->format('Y-m-d') !== $from->format('Y-m-d')) {
            return false;
        }
        if (!in_array($content->getStatus()?->getName(), self::OPEN_STATUSES, true)) {
            return false;
        }

        // Écart nul ou négatif (échéance repoussée chaque jour par Asana) : on reprend l'écart habituel.
        $gap = (int) $from->diff($oldPub)->format('%r%a');
        if ($gap < 1) {
            $gap = VideoMontageDueOnResolver::MONTAGE_LEAD_DAYS;
        }

        $to = max($newPub->modify('-'.$gap.' days'), $today);
        if ($to == $from) {
            return false;
        }

        $content->setAsanaMontageDueOn($to);
        $this->shifts[$id] = ['from' => $from, 'to' => $to, 'asana' => null];

        return true;
    }

    /** @return array{from: \DateTimeImmutable, to: \DateTimeImmutable, asana: ?string}|null */
    public function shiftFor(Content $content): ?array
    {
        return $this->shifts[$content->getId() ?? 0] ?? null;
    }

    public function reportAsana(Content $content, string $result): void
    {
        if (isset($this->shifts[$content->getId() ?? 0])) {
            $this->shifts[$content->getId()]['asana'] = $result;
        }
    }

    /** @return array{text: string, warning: bool}|null */
    public function messageFor(Content $content): ?array
    {
        $shift = $this->shiftFor($content);
        if ($shift === null) {
            return null;
        }

        $date = $shift['to']->format('d/m/Y');

        return match ($shift['asana']) {
            self::ASANA_OK => ['text' => 'Échéance Asana du montage déplacée au '.$date.'.', 'warning' => false],
            self::ASANA_FAILED => ['text' => 'Date enregistrée, mais Asana n\'a pas répondu : mettez l\'échéance de la tâche au '.$date.' dans Asana.', 'warning' => true],
            self::ASANA_NO_TASK => $content->getStatus()?->getName() === 'Montage à faire'
                ? ['text' => 'Montage déplacé au '.$date.', mais aucune tâche Asana n\'est liée : le monteur ne voit pas le changement.', 'warning' => true]
                : ['text' => 'Montage souhaité déplacé au '.$date.'.', 'warning' => false],
            default => ['text' => 'Montage souhaité déplacé au '.$date.'.', 'warning' => false],
        };
    }
}
