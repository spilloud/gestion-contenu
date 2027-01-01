<?php

namespace App\Repository;

use App\Entity\Campaign;
use App\Entity\Client;
use App\Entity\Content;
use App\Entity\Status;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Content>
 */
class ContentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Content::class);
    }

    /**
     * Une tâche Asana montage ne peut être liée qu'à une seule fiche vidéo.
     */
    public function isAsanaTaskGidLinkedToOtherContent(string $taskGid, ?int $excludeContentId = null): bool
    {
        $taskGid = trim($taskGid);
        if ($taskGid === '') {
            return false;
        }

        $qb = $this->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('c.asanaTaskGid = :gid')
            ->setParameter('gid', $taskGid)
            ->setMaxResults(1);

        if ($excludeContentId !== null) {
            $qb->andWhere('c.id != :excludeId')->setParameter('excludeId', $excludeContentId);
        }

        return $qb->getQuery()->getOneOrNullResult() !== null;
    }

    /**
     * @param int[]|null $clientIds
     * @param int[]|null $statusIds
     * @param int[]|null $formatIds
     * @param \DateTimeInterface|null $monthStart
     * @param \DateTimeInterface|null $monthEnd
     * @param bool                  $withTeamComments Si true : joint les commentaires (retours équipe) pour le rapport / évite le chargement paresseux ligne à ligne.
     * @return Content[]
     */
    public function findByFilters(
        ?array $clientIds = null,
        ?array $statusIds = null,
        ?array $formatIds = null,
        ?\DateTimeInterface $monthStart = null,
        ?\DateTimeInterface $monthEnd = null,
        bool $withTeamComments = false,
    ): array {
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')
            ->leftJoin('cl.communityManager', 'cm')
            ->addSelect('cl', 'cm')
            ->leftJoin('c.status', 's')
            ->leftJoin('c.format', 'f')
            ->addSelect('s', 'f');

        if ($withTeamComments) {
            // Pas de distinct() : sous PostgreSQL, DISTINCT sur une requête qui inclut
            // l’entité User (colonne roles en json) provoque SQLSTATE[42883].
            // L’hydratation Doctrine déduplique déjà les Content par identifiant.
            $qb->leftJoin('c.comments', 'com')->addSelect('com')
                ->leftJoin('com.author', 'cca')->addSelect('cca');
        }

        if (!empty($clientIds)) {
            $qb->andWhere('c.client IN (:clientIds)')
                ->setParameter('clientIds', $clientIds);
        }

        if (!empty($statusIds)) {
            $qb->andWhere('c.status IN (:statusIds)')
                ->setParameter('statusIds', $statusIds);
        }

        if (!empty($formatIds)) {
            $qb->andWhere('c.format IN (:formatIds)')
                ->setParameter('formatIds', $formatIds);
        }

        if ($monthStart !== null) {
            $qb->andWhere('c.scheduledDate >= :monthStart')
                ->setParameter('monthStart', $monthStart);
        }

        if ($monthEnd !== null) {
            $qb->andWhere('c.scheduledDate <= :monthEnd')
                ->setParameter('monthEnd', $monthEnd);
        }

        return $qb
            ->addOrderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('cm.name', 'ASC')
            ->addOrderBy('cl.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Contenus d’un client sur une plage (vue campagne), avec format + catégorie.
     *
     * @return Content[]
     */
    public function findForCampaignGrid(
        Client $client,
        \DateTimeInterface $rangeStart,
        \DateTimeInterface $rangeEnd,
    ): array {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.campaignCategory', 'cc')->addSelect('cc')
            ->andWhere('c.client = :client')
            ->andWhere('c.scheduledDate >= :rangeStart')
            ->andWhere('c.scheduledDate <= :rangeEnd')
            ->setParameter('client', $client)
            ->setParameter('rangeStart', $rangeStart)
            ->setParameter('rangeEnd', $rangeEnd)
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Contenus futurs non classés (sans catégorie de cette campagne), pour le casier.
     *
     * @return Content[]
     */
    public function findUnclassifiedFromDateForClient(
        Client $client,
        Campaign $campaign,
        \DateTimeInterface $fromDate,
        ?\DateTimeInterface $untilDate = null,
    ): array {
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.campaignCategory', 'cc')->addSelect('cc')
            ->andWhere('c.client = :client')
            ->andWhere('c.scheduledDate >= :fromDate')
            ->andWhere('c.campaignCategory IS NULL OR cc.campaign != :campaign')
            ->setParameter('client', $client)
            ->setParameter('fromDate', $fromDate)
            ->setParameter('campaign', $campaign);

        if ($untilDate !== null) {
            $qb->andWhere('c.scheduledDate <= :untilDate')
                ->setParameter('untilDate', $untilDate);
        }

        return $qb
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Contenus futurs d’un client (à partir d’aujourd’hui), pour le casier campagne.
     *
     * @return Content[]
     */
    public function findFutureFromDateForClient(
        Client $client,
        \DateTimeInterface $fromDate,
        ?\DateTimeInterface $untilDate = null,
    ): array {
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.campaignCategory', 'cc')->addSelect('cc')
            ->andWhere('c.client = :client')
            ->andWhere('c.scheduledDate >= :fromDate')
            ->setParameter('client', $client)
            ->setParameter('fromDate', $fromDate);

        if ($untilDate !== null) {
            $qb->andWhere('c.scheduledDate <= :untilDate')
                ->setParameter('untilDate', $untilDate);
        }

        return $qb
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Tous les contenus planifiés du client sur une année (passés, brouillons, tous statuts).
     *
     * @return Content[]
     */
    public function findByClientForYearPlanning(
        Client $client,
        \DateTimeInterface $yearStart,
        \DateTimeInterface $yearEnd,
    ): array {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->andWhere('c.client = :client')
            ->andWhere('c.scheduledDate >= :yearStart')
            ->andWhere('c.scheduledDate <= :yearEnd')
            ->setParameter('client', $client)
            ->setParameter('yearStart', $yearStart)
            ->setParameter('yearEnd', $yearEnd)
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Content[]
     */
    public function findByClientAndArchiveState(Client $client, bool $archives): array
    {
        $today = new \DateTimeImmutable('today');

        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')
            ->leftJoin('c.status', 's')
            ->addSelect('f', 's')
            ->andWhere('c.client = :client')
            ->setParameter('client', $client)
            ->setParameter('today', $today);

        if ($archives) {
            $qb->andWhere('c.scheduledDate < :today')
                ->orderBy('c.scheduledDate', 'DESC');
        } else {
            $qb->andWhere('c.scheduledDate >= :today')
                ->orderBy('c.scheduledDate', 'ASC');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Vidéos non publiées pour le planning monteur (hors archives implicites).
     *
     * @return Content[]
     */
    public function findVideosForEditorPlanning(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->leftJoin('cl.editor', 'cle')->addSelect('cle')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.videoEditor', 've')->addSelect('ve')
            ->andWhere('LOWER(f.name) IN (:videoNames)')
            ->andWhere('s.name != :published')
            ->setParameter('videoNames', ['vidéo', 'video'])
            ->setParameter('published', 'Publiée')
            ->orderBy('c.scheduledDate', 'ASC')
            ->addOrderBy('cl.name', 'ASC')
            ->addOrderBy('c.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Contenus d'un client avec au moins une tâche Asana liée.
     *
     * @return Content[]
     */
    public function findContentsWithAsanaLinksForClient(Client $client): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->andWhere('c.client = :client')
            ->andWhere('c.asanaTaskGid IS NOT NULL OR c.asanaSubtitlesTaskGid IS NOT NULL')
            ->setParameter('client', $client)
            ->orderBy('c.scheduledDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @deprecated Utiliser findContentsWithAsanaLinksForClient
     *
     * @return Content[]
     */
    public function findVideosWithAsanaLinksForClient(Client $client): array
    {
        return $this->findContentsWithAsanaLinksForClient($client);
    }

    /**
     * En retard = date de publication passée et pas encore programmé ni publié (alias « c »).
     */
    public function restrictToLate(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            ->andWhere('c.scheduledDate < :lateBefore')
            ->andWhere('c.status NOT IN (SELECT lateStatus.id FROM '.Status::class.' lateStatus WHERE lateStatus.name IN (:lateDone))')
            ->setParameter('lateBefore', new \DateTimeImmutable('today'))
            ->setParameter('lateDone', ['Programmée', 'Publiée']);
    }

    /**
     * Contenus non publiés avec tâche Asana (cron sync).
     *
     * @return Content[]
     */
    public function findContentsForAsanaSync(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->leftJoin('c.status', 's')->addSelect('s')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->andWhere('s.name != :published')
            ->andWhere('c.asanaTaskGid IS NOT NULL OR c.asanaSubtitlesTaskGid IS NOT NULL')
            ->setParameter('published', 'Publiée')
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Vidéos récentes à monter sans tâche Asana liée (réponse d'Asana perdue à la création).
     *
     * @return Content[]
     */
    public function findRecentVideosWithoutMontageTask(\DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 40): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin('c.format', 'f')->addSelect('f')
            ->innerJoin('c.status', 's')->addSelect('s')
            ->innerJoin('c.client', 'cl')->addSelect('cl')
            ->andWhere('LOWER(f.name) IN (:video)')->setParameter('video', ['vidéo', 'video'])
            ->andWhere('s.name = :status')->setParameter('status', 'Montage à faire')
            ->andWhere('c.asanaTaskGid IS NULL')
            ->andWhere('c.createdAt BETWEEN :from AND :to')->setParameter('from', $from)->setParameter('to', $to)
            ->orderBy('c.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @deprecated Utiliser findContentsForAsanaSync
     *
     * @return Content[]
     */
    public function findVideosForAsanaSync(): array
    {
        return $this->findContentsForAsanaSync();
    }

    /**
     * Légendes demandées à Lucy et pas encore reçues, la plus ancienne d'abord.
     *
     * @return Content[]
     */
    public function findCaptionRequests(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->leftJoin('c.format', 'f')->addSelect('f')
            ->andWhere('c.captionRequestedAt IS NOT NULL')
            ->orderBy('c.captionRequestedAt', 'ASC')
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();
    }

    /**
     * Vidéos non publiées, prévues depuis moins de 30 jours ou à venir, sans texte.
     *
     * @return Content[]
     */
    public function findVideosWithoutText(): array
    {
        return $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')
            ->innerJoin('c.format', 'f')->addSelect('f')
            ->innerJoin('c.status', 's')->addSelect('s')
            ->andWhere('LOWER(f.name) IN (:videoNames)')
            ->andWhere('s.name != :published')
            ->andWhere('c.videoPrompterText IS NULL')
            ->andWhere('c.scheduledDate >= :since')
            ->setParameter('videoNames', ['vidéo', 'video'])
            ->setParameter('published', 'Publiée')
            ->setParameter('since', new \DateTimeImmutable('-30 days'))
            ->orderBy('s.sortOrder', 'DESC')
            ->addOrderBy('c.scheduledDate', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Recherche du haut de page : chaque mot doit être dans le titre ou le nom du client, sans tenir
     * compte des accents ni des majuscules. Les dates les plus proches d'aujourd'hui d'abord.
     *
     * @return list<array{id: int, title: string, scheduled_date: string, client: string, format: string, status: string}>
     */
    public function searchByText(string $query, int $limit = 12): array
    {
        [$where, $params] = self::searchWords($query, "c.title || ' ' || cl.name");

        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT c.id, c.title, c.scheduled_date, cl.name AS client, f.name AS format, s.name AS status
             FROM content c
             JOIN client cl ON cl.id = c.client_id
             JOIN format f ON f.id = c.format_id
             JOIN status s ON s.id = c.status_id
             WHERE '.$where.'
             ORDER BY abs(c.scheduled_date - CURRENT_DATE), c.id DESC
             LIMIT '.$limit,
            $params,
        );
    }

    /** @return list<array{id: int, name: string}> */
    public function searchClientsByText(string $query, int $limit = 5): array
    {
        [$where, $params] = self::searchWords($query, 'cl.name');

        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT cl.id, cl.name FROM client cl WHERE cl.is_archived = false AND '.$where.' ORDER BY cl.name LIMIT '.$limit,
            $params,
        );
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function searchWords(string $query, string $column): array
    {
        $normalize = static fn (string $expr): string => sprintf(
            "translate(replace(lower(%s), '’', ''''), 'àâäáãéèêëíìîïóòôöõúùûüçñ', 'aaaaaeeeeiiiiooooouuuucn')",
            $expr,
        );

        $where = [];
        $params = [];
        foreach (array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $i => $word) {
            $where[] = $normalize($column).' LIKE '.$normalize(':w'.$i);
            $params['w'.$i] = '%'.addcslashes($word, '%_\\').'%';
        }

        return [$where === [] ? 'false' : implode(' AND ', $where), $params];
    }
}
