<?php

namespace App\Repository;

use App\Entity\Article;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\Persistence\ManagerRegistry;
use Generator;

/**
 * @extends ServiceEntityRepository<Article>
 */
class ArticleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Article::class);
    }

    /**
     * Retrieves all articles as an iterable.
     *
     * Unlike findAll() which loads all results into memory,
     * toIterable() uses a database cursor and hydrates
     * entities one by one, significantly reducing memory footprint.
     *
     * @return iterable<Article>
     */
    public function findAllIterable(): iterable
    {
        return $this->createQueryBuilder('a')
            ->getQuery()
            ->toIterable();
    }

    /**
     * Retrieves all articles as arrays instead of entities.
     *
     * HYDRATE_ARRAY skips entity hydration entirely, returning plain arrays.
     * This is faster and uses less memory since:
     * - No object instantiation
     * - No UnitOfWork tracking
     * - No proxy objects for relations
     *
     * @return iterable<array<string, mixed>>
     */
    public function findAllAsArrayIterable(): iterable
    {
        return $this->createQueryBuilder('a')
            ->getQuery()
            ->toIterable([], AbstractQuery::HYDRATE_ARRAY);
    }

    /**
     * Retrieves all articles WITH their comments using batch processing.
     *
     * This method solves the N+1 problem when accessing relations:
     * - toIterable() cannot be used with LEFT JOIN + addSelect (collections)
     * - Accessing $article->getComments() in a loop causes N+1 queries
     *
     * Solution: fetch articles in small batches with their comments pre-loaded,
     * then clear the UnitOfWork after each batch to free memory.
     *
     * @param int $maxResults Number of articles per batch (default: 100)
     * @return Generator<Article>
     */
    public function findAllAsBatchIterable(int $maxResults = 100): Generator
    {
        $offset = 0;

        do {
            $articles = $this->createQueryBuilder('a')
                ->leftJoin('a.comments', 'c')
                ->addSelect('c')
                ->orderBy('a.id', 'ASC')
                ->setFirstResult($offset)
                ->setMaxResults($maxResults)
                ->getQuery()
                ->getResult();

            foreach ($articles as $article) {
                yield $article;
            }

            $count = count($articles);
            $offset += $maxResults;

            // Clear EntityManager to free memory after each batch
            $this->getEntityManager()->clear();

        } while ($count === $maxResults);
    }

    /**
     * Retrieves all articles WITH their comments using cursor-based pagination.
     *
     * Unlike OFFSET pagination which slows down as offset grows,
     * cursor pagination (WHERE id > :lastId) maintains constant performance
     * because it uses the primary key index directly.
     *
     * Performance comparison on 2M articles:
     * - OFFSET 1,900,000: ~30 seconds (scans all previous rows)
     * - WHERE id > 1900000: ~10ms (direct index lookup)
     *
     * @param int $batchSize Number of articles per batch (default: 100)
     * @return Generator<Article>
     */
    public function findAllWithCommentsByCursor(int $batchSize = 100): Generator
    {
        $lastId = 0;

        do {
            $articles = $this->createQueryBuilder('a')
                ->leftJoin('a.comments', 'c')
                ->addSelect('c')
                ->where('a.id > :lastId')
                ->setParameter('lastId', $lastId)
                ->orderBy('a.id', 'ASC')
                ->setMaxResults($batchSize)
                ->getQuery()
                ->getResult();

            $lastArticle = null;

            foreach ($articles as $lastArticle) {
                yield $lastArticle;
            }

            if ($lastArticle !== null) {
                $lastId = $lastArticle->getId();
            }

            // Clear EntityManager to free memory after each batch
            $this->getEntityManager()->clear();

        } while ($lastArticle !== null);
    }
}
