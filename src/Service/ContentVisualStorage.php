<?php

namespace App\Service;

use App\Entity\Content;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Visuel d'un contenu (miniature vidéo ou image du post), gardé hors du dossier public.
 * Les liens kDrive ne sont pas affichables : ils exigent une connexion.
 */
final class ContentVisualStorage
{
    public const MAX_BYTES = 2_000_000;

    private const EXTENSIONS = [
        \IMAGETYPE_JPEG => 'jpg',
        \IMAGETYPE_PNG => 'png',
        \IMAGETYPE_WEBP => 'webp',
    ];

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/uploads/visuals')]
        private readonly string $directory,
    ) {
    }

    /**
     * Écrit le fichier et pose son nom sur le contenu (flush à la charge de l'appelant).
     *
     * @throws \InvalidArgumentException si ce n'est pas une image acceptée
     */
    public function store(Content $content, string $bytes): void
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Image vide ou trop lourde (2 Mo maximum).');
        }
        $info = @getimagesizefromstring($bytes);
        $extension = $info === false ? null : (self::EXTENSIONS[$info[2]] ?? null);
        if ($extension === null) {
            throw new \InvalidArgumentException('Format non reconnu : JPG, PNG ou WebP uniquement.');
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Dossier des visuels inaccessible.');
        }

        $filename = sprintf('%d-%s.%s', $content->getId(), bin2hex(random_bytes(8)), $extension);
        if (@file_put_contents($this->directory.'/'.$filename, $bytes, \LOCK_EX) === false) {
            throw new \RuntimeException('Écriture du visuel impossible.');
        }

        $this->remove($content);
        $content->setVisualFilename($filename);
    }

    public function remove(Content $content): void
    {
        $path = $this->path($content);
        if ($path !== null) {
            @unlink($path);
        }
        $content->setVisualFilename(null);
    }

    public function path(Content $content): ?string
    {
        $filename = $content->getVisualFilename();
        if ($filename === null || basename($filename) !== $filename) {
            return null;
        }
        $path = $this->directory.'/'.$filename;

        return is_file($path) ? $path : null;
    }
}
