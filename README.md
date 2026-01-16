# Big Query - Traitement de larges datasets avec Doctrine

Ce projet démontre comment traiter efficacement de larges volumes de données avec Doctrine ORM, et quand il devient nécessaire d'utiliser des alternatives.

## Entités

### Article

| Propriété   | Type               | Description                          |
|-------------|--------------------|--------------------------------------|
| id          | int (auto)         | Identifiant unique                   |
| title       | string (255)       | Titre de l'article                   |
| content     | text               | Contenu de l'article                 |
| author      | string (100)       | Nom de l'auteur                      |
| createdAt   | datetime_immutable | Date de création                     |
| updatedAt   | datetime_immutable | Date de mise à jour (nullable)       |
| status      | string (20)        | Statut (draft, published, archived)  |
| viewCount   | int                | Nombre de vues (default: 0)          |
| comments    | Collection         | Relation OneToMany vers Comment      |

### Comment

| Propriété   | Type               | Description                          |
|-------------|--------------------|--------------------------------------|
| id          | int (auto)         | Identifiant unique                   |
| article     | Article            | Relation ManyToOne vers Article      |
| author      | string (100)       | Nom de l'auteur du commentaire       |
| email       | string (255)       | Email de l'auteur (nullable)         |
| content     | text               | Contenu du commentaire               |
| createdAt   | datetime_immutable | Date de création                     |
| isApproved  | bool               | Commentaire approuvé (default: false)|
| rating      | int                | Note attribuée (nullable)            |

## Relations

```
Article (1) ←――――――→ (*) Comment
         OneToMany / ManyToOne
```

- Un **Article** peut avoir plusieurs **Comments** (OneToMany)
- Un **Comment** appartient à un seul **Article** (ManyToOne)
- La suppression d'un Article entraîne la suppression de ses Comments (`orphanRemoval: true`)

## Index

Les index suivants ont été ajoutés pour optimiser les requêtes fréquentes :

### Article

| Index                    | Colonne      | Utilisation                              |
|--------------------------|--------------|------------------------------------------|
| idx_article_status       | status       | Filtrage par statut (published, draft)   |
| idx_article_created_at   | created_at   | Tri et filtrage par date                 |

### Comment

| Index                    | Colonne      | Utilisation                              |
|--------------------------|--------------|------------------------------------------|
| idx_comment_article      | article_id   | Jointures et récupération par article    |
| idx_comment_created_at   | created_at   | Tri chronologique des commentaires       |
| idx_comment_approved     | is_approved  | Filtrage des commentaires approuvés      |

## Installation

```bash
composer install
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

---

## Exemples de traitement de larges datasets

**Contexte** : Notre base de données contient 2 000 000 d'articles. L'objectif est d'exporter ces données dans un fichier CSV téléchargeable. Chaque exemple présente une approche différente avec ses avantages et inconvénients.

---

### 1. `toIterable()` avec `clear()` périodique

**Problème** : Pour palier à `findAll()` ou `getResult()` qui charge toutes les entités en mémoire, provoquant un crash. La meilleur solution et la plus rapide a mettre en place est `toIterable()`
De plus, même avec un itérateur, Doctrine garde les entités dans l'UnitOfWork (identity map), ce qui fait augmenter la mémoire progressivement.

**Solution** : Utiliser `toIterable()` qui hydrate les entités une par une, combiné avec `clear()` périodique pour libérer la mémoire.

```php
// ArticleRepository.php

public function findAllIterable(): iterable
{
    return $this->createQueryBuilder('a')
        ->getQuery()
        ->toIterable();
}
```

```php
// ArticleController.php

#[Route('/export', name: 'article_export', methods: ['GET'])]
public function export(
    ArticleRepository $articleRepository,
    EntityManagerInterface $entityManager,
): StreamedResponse {
    $response = new StreamedResponse(function () use ($articleRepository, $entityManager) {
        $handle = fopen('php://output', 'w');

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

            // Clear EntityManager every batch to free memory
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
```

**Points clés** :

| Technique           | Rôle                                                      |
|---------------------|-----------------------------------------------------------|
| `toIterable()`      | Curseur DB, hydratation à la demande                      |
| `StreamedResponse`  | Envoie les données au client progressivement (pas de buffer) |
| `clear()`           | Détache les entités de l'UnitOfWork, libère la mémoire    |
| `batchSize = 1000`  | Compromis entre performance et mémoire                    |

**Route** : `GET /article/export`

---

### 2. `HYDRATE_ARRAY` pour éviter l'hydratation d'entités

**Problème** : L'hydratation d'entités a un coût (instanciation d'objets, tracking UnitOfWork). Pour un simple export, on n'a pas besoin d'objets complets ni de `clear()`.

**Solution** : Utiliser `HYDRATE_ARRAY` qui retourne des tableaux associatifs au lieu d'entités. Pas de tracking dans l'UnitOfWork, donc pas besoin de `clear()`.

```php
// ArticleRepository.php

public function findAllAsArrayIterable(): iterable
{
    return $this->createQueryBuilder('a')
        ->getQuery()
        ->toIterable([], AbstractQuery::HYDRATE_ARRAY);
}
```

```php
// ArticleController.php

#[Route('/export-array', name: 'article_export_array', methods: ['GET'])]
public function exportArray(ArticleRepository $articleRepository): StreamedResponse
{
    $response = new StreamedResponse(function () use ($articleRepository) {
        $handle = fopen('php://output', 'w');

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
```

**Comparaison avec l'exemple précédent** :

| Aspect                | Exemple 1 (`toIterable`)       | Exemple 2 (`HYDRATE_ARRAY`)    |
|-----------------------|--------------------------------|--------------------------------|
| Type de retour        | Entité (objet)                 | Tableau associatif             |
| UnitOfWork tracking   | Oui → besoin de `clear()`      | Non → pas de `clear()`         |
| Mémoire par ligne     | ~2-4 Ko                        | ~0.5-1 Ko                      |
| Accès aux données     | `$article->getTitle()`         | `$article['title']`            |
| Méthodes métier       | Disponibles                    | Non disponibles                |

**Route** : `GET /article/export-array`

---

### 3. Batch processing pour charger les relations (éviter N+1)

**Problème** : Le client demande d'inclure des données des commentaires dans l'export (nombre de comments, moyenne des notes...). Avec 2 000 000 d'articles et parfois 100 comments par article, deux erreurs classiques :

1. **LEFT JOIN + addSelect sur toute la table** : 2M articles × 100 comments = 200M de lignes → crash mémoire
2. **toIterable() + `$article->getComments()` dans la boucle** : déclenche une requête par article → 2M requêtes N+1

**Solution** : Traiter les articles par batch avec les relations pré-chargées. On utilise `getResult()` (et non `toIterable()`) car Doctrine ne supporte pas les collections avec `toIterable()`. Le batch est limité (ex: 100 articles), donc la mémoire reste contrôlée.

```php
// ArticleRepository.php

public function findAllAsBatchIterable(int $maxResults = 100): \Generator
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
```

```php
// ArticleController.php

#[Route('/export-with-comments', name: 'article_export_with_comments', methods: ['GET'])]
public function exportWithComments(ArticleRepository $articleRepository): StreamedResponse
{
    $response = new StreamedResponse(function () use ($articleRepository) {
        $handle = fopen('php://output', 'w');

        fputcsv($handle, [
            'ID', 'Title', 'Author', 'Status', 'View Count', 'Created At',
            'Comments Count', 'Approved Comments', 'Avg Rating',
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
```

**Points clés** :

| Technique                  | Rôle                                                       |
|----------------------------|------------------------------------------------------------|
| `leftJoin` + `addSelect`   | Charge les comments en UNE requête par batch (pas de N+1)  |
| `setMaxResults(100)`       | Limite la taille du batch pour contrôler la mémoire        |
| `orderBy('a.id')`          | Garantit un ordre cohérent pour la pagination              |
| `yield`                    | Retourne les articles un par un tout en gardant le batch   |
| `clear()` après chaque batch | Libère la mémoire avant le prochain batch               |

**Limite de cette approche** : La pagination par OFFSET devient lente sur les gros volumes. Quand l'offset atteint 1 900 000, 
PostgreSQL doit scanner toutes ces lignes avant de retourner les 100 suivantes. Pour des volumes encore plus importants, 
une pagination par curseur (`WHERE a.id > :lastId`) serait plus performante (voir exemple 4).

**Route** : `GET /article/export-with-comments`

---

### 4. Pagination par curseur pour performance constante

**Problème** : L'approche OFFSET de l'exemple 3 devient lente au fur et à mesure que l'on avance dans les données. Sur 2 000 000 d'articles :

| Batch               | OFFSET        | Temps approximatif |
|---------------------|---------------|-------------------|
| 1 (début)           | 0             | ~10 ms            |
| 10 000              | 1 000 000     | ~15 secondes      |
| 19 000              | 1 900 000     | ~30 secondes      |

Pourquoi ? Avec OFFSET, PostgreSQL doit scanner toutes les lignes précédentes avant de retourner le batch demandé.

**Solution** : Utiliser la pagination par curseur (`WHERE id > :lastId`). Cette méthode utilise directement l'index sur la clé primaire,
garantissant un temps constant quel que soit la position dans les données.

```php
// ArticleRepository.php

public function findAllWithCommentsByCursor(int $batchSize = 100): \Generator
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

        // $lastId n'est update qu'une fois par batch (micro-optimisation)
        // si $articles est empty dans le dernier batch $lastArticle reste a null se qui met fien a la boucle while
        if ($lastArticle !== null) {
            $lastId = $lastArticle->getId();
        }

        // Clear EntityManager to free memory after each batch
        $this->getEntityManager()->clear();

    } while ($lastArticle !== null);
}
```

```php
// ArticleController.php

#[Route('/export-with-comments-cursor', name: 'article_export_with_comments_cursor', methods: ['GET'])]
public function exportWithCommentsCursor(ArticleRepository $articleRepository): StreamedResponse
{
    $response = new StreamedResponse(function () use ($articleRepository) {
        $handle = fopen('php://output', 'w');

        fputcsv($handle, [
            'ID', 'Title', 'Author', 'Status', 'View Count', 'Created At',
            'Comments Count', 'Approved Comments', 'Avg Rating',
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
```

**Comparaison OFFSET vs Curseur** :

| Aspect                     | OFFSET (`setFirstResult`)       | Curseur (`WHERE id > :lastId`)  |
|----------------------------|--------------------------------|----------------------------------|
| Performance batch 1        | ~10 ms                         | ~10 ms                           |
| Performance batch 19 000   | ~30 secondes                   | ~10 ms                           |
| Utilisation index          | Non (scan séquentiel)          | Oui (index lookup)               |
| Complexité code            | Simple                         | Légèrement plus complexe         |
| Données insérées en cours  | Peut causer des doublons/sauts | Cohérent (basé sur ID)           |

**Quand utiliser le curseur** :
- Datasets > 100 000 lignes
- Exports longs où la performance constante est critique
- Données potentiellement modifiées pendant l'export

**Route** : `GET /article/export-with-comments-cursor`
