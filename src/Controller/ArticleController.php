<?php

namespace App\Controller;

use App\Repository\ArticleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/article')]
class ArticleController extends AbstractController
{
    /**
     * Exports all articles to a CSV file using toIterable().
     *
     * This action demonstrates how to handle large datasets (2M+ rows)
     * without running out of memory by:
     * - Using toIterable() instead of findAll()
     * - Using StreamedResponse to send data progressively
     * - Clearing the EntityManager periodically to free memory
     */
    #[Route('/export', name: 'article_export', methods: ['GET'])]
    public function export(
        ArticleRepository $articleRepository,
        EntityManagerInterface $entityManager,
    ): StreamedResponse {
        $response = new StreamedResponse(function () use ($articleRepository, $entityManager) {
            $handle = fopen('php://output', 'w');

            // CSV header
            fputcsv($handle, ['ID', 'Title', 'Author', 'Status', 'View Count', 'Created At']);

            $count = 0;
            $batchSize = 1000;

            foreach ($articleRepository->findAllIterable() as $article) {
                fputcsv($handle, [
                    $article->getId(),
                    $article->getTitle(),
                    $article->getAuthor(),
                    $article->getStatus(),
                    $article->getViewCount(),
                    $article->getCreatedAt()->format('Y-m-d H:i:s'),
                ]);

                $count++;

                // Clear EntityManager every batch (1000 entities) to free memory
                // Without this, Doctrine keeps all entities in the UnitOfWork
                if ($count % $batchSize === 0) {
                    $entityManager->clear();
                }
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="articles_export.csv"');

        return $response;
    }

    /**
     * Exports all articles to CSV using HYDRATE_ARRAY.
     *
     * This approach is more efficient than entity hydration because:
     * - No object instantiation overhead
     * - No UnitOfWork tracking (no need for clear())
     * - Faster iteration over results
     *
     * Trade-off: You lose entity methods and type safety.
     */
    #[Route('/export-array', name: 'article_export_array', methods: ['GET'])]
    public function exportArray(ArticleRepository $articleRepository): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($articleRepository) {
            $handle = fopen('php://output', 'w');

            // CSV header
            fputcsv($handle, ['ID', 'Title', 'Author', 'Status', 'View Count', 'Created At']);

            foreach ($articleRepository->findAllAsArrayIterable() as $article) {
                fputcsv($handle, [
                    $article['id'],
                    $article['title'],
                    $article['author'],
                    $article['status'],
                    $article['viewCount'],
                    $article['createdAt']->format('Y-m-d H:i:s'),
                ]);
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="articles_export_array.csv"');

        return $response;
    }

    /**
     * Exports all articles WITH comments data using batch processing.
     *
     * This action demonstrates how to handle relations without N+1 problem:
     * - toIterable() cannot be used with LEFT JOIN + addSelect
     * - Accessing $article->getComments() in loop causes N+1 queries
     *
     * Solution: batch processing with pre-loaded relations.
     * The clear() is handled inside the repository method.
     */
    #[Route('/export-with-comments', name: 'article_export_with_comments', methods: ['GET'])]
    public function exportWithComments(ArticleRepository $articleRepository): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($articleRepository) {
            $handle = fopen('php://output', 'w');

            // CSV header with comments data
            fputcsv($handle, [
                'ID',
                'Title',
                'Author',
                'Status',
                'View Count',
                'Created At',
                'Comments Count',
                'Approved Comments',
                'Avg Rating',
            ]);

            foreach ($articleRepository->findAllAsBatchIterable() as $article) {
                $comments = $article->getComments();
                $approvedCount = 0;
                $totalRating = 0;
                $ratingCount = 0;

                foreach ($comments as $comment) {
                    if ($comment->isApproved()) {
                        $approvedCount++;
                    }
                    if ($comment->getRating() !== null) {
                        $totalRating += $comment->getRating();
                        $ratingCount++;
                    }
                }

                $avgRating = $ratingCount > 0 ? round($totalRating / $ratingCount, 2) : null;

                fputcsv($handle, [
                    $article->getId(),
                    $article->getTitle(),
                    $article->getAuthor(),
                    $article->getStatus(),
                    $article->getViewCount(),
                    $article->getCreatedAt()->format('Y-m-d H:i:s'),
                    $comments->count(),
                    $approvedCount,
                    $avgRating ?? 'N/A',
                ]);
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="articles_with_comments_export.csv"');

        return $response;
    }

    /**
     * Exports all articles WITH comments using cursor-based pagination.
     *
     * This action improves on the previous batch approach by using
     * cursor pagination (WHERE id > :lastId) instead of OFFSET.
     *
     * OFFSET becomes slow on large datasets because the database must
     * scan all previous rows. Cursor pagination uses the index directly,
     * maintaining constant performance regardless of position.
     */
    #[Route('/export-with-comments-cursor', name: 'article_export_with_comments_cursor', methods: ['GET'])]
    public function exportWithCommentsCursor(ArticleRepository $articleRepository): StreamedResponse
    {
        $response = new StreamedResponse(function () use ($articleRepository) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'ID',
                'Title',
                'Author',
                'Status',
                'View Count',
                'Created At',
                'Comments Count',
                'Approved Comments',
                'Avg Rating',
            ]);

            foreach ($articleRepository->findAllWithCommentsByCursor() as $article) {
                $comments = $article->getComments();
                $approvedCount = 0;
                $totalRating = 0;
                $ratingCount = 0;

                foreach ($comments as $comment) {
                    if ($comment->isApproved()) {
                        $approvedCount++;
                    }
                    if ($comment->getRating() !== null) {
                        $totalRating += $comment->getRating();
                        $ratingCount++;
                    }
                }

                $avgRating = $ratingCount > 0 ? round($totalRating / $ratingCount, 2) : null;

                fputcsv($handle, [
                    $article->getId(),
                    $article->getTitle(),
                    $article->getAuthor(),
                    $article->getStatus(),
                    $article->getViewCount(),
                    $article->getCreatedAt()->format('Y-m-d H:i:s'),
                    $comments->count(),
                    $approvedCount,
                    $avgRating ?? 'N/A',
                ]);
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="articles_with_comments_cursor_export.csv"');

        return $response;
    }
}
