<?php
declare(strict_types=1);

function reviews_validate_submission(mixed $ratingValue, mixed $commentValue, mixed $branchIdValue): array
{
    $rating = is_scalar($ratingValue) ? filter_var($ratingValue, FILTER_VALIDATE_INT) : false;
    $comment = is_string($commentValue) ? trim($commentValue) : '';
    $characterCount = preg_match_all('/./us', $comment);
    $branchId = is_scalar($branchIdValue) ? filter_var($branchIdValue, FILTER_VALIDATE_INT) : false;

    if (
        $rating === false || $rating < 1 || $rating > 5 ||
        $characterCount === false || $characterCount < 10 || $characterCount > 1000 ||
        $branchId === false || $branchId < 1
    ) {
        throw new InvalidArgumentException('Selecciona una sucursal, de 1 a 5 estrellas y escribe de 10 a 1000 caracteres.');
    }

    return [
        'rating' => $rating,
        'comment' => $comment,
        'branch_id' => $branchId,
    ];
}

function reviews_assert_active_branch(PDO $pdo, int $branchId): void
{
    $statement = $pdo->prepare('SELECT activa FROM sucursales WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $branchId]);
    $active = $statement->fetchColumn();
    if ($active === false || (int) $active !== 1) {
        throw new OutOfBoundsException('La sucursal no existe o no está activa.');
    }
}

function reviews_list_for_branch(PDO $pdo, ?int $branchId): array
{
    if ($branchId === null) {
        $statement = $pdo->query(
            'SELECT autor AS author, calificacion AS rating, comentario AS comment,
                    creada_en AS created_at, actualizada_en AS updated_at
             FROM resenas WHERE branch_id IS NULL
             ORDER BY actualizada_en DESC, id DESC LIMIT 30'
        );
    } else {
        reviews_assert_active_branch($pdo, $branchId);
        $statement = $pdo->prepare(
            'SELECT autor AS author, calificacion AS rating, comentario AS comment,
                    creada_en AS created_at, actualizada_en AS updated_at
             FROM resenas WHERE branch_id = :branch_id
             ORDER BY actualizada_en DESC, id DESC LIMIT 30'
        );
        $statement->execute(['branch_id' => $branchId]);
    }

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function reviews_save_for_branch(
    PDO $pdo,
    int $userId,
    string $username,
    int $rating,
    string $comment,
    int $branchId
): void {
    reviews_assert_active_branch($pdo, $branchId);
    $statement = $pdo->prepare(
        'INSERT INTO resenas (usuario_id, branch_id, autor, calificacion, comentario)
         VALUES (:user_id, :branch_id, :author, :rating, :comment)
         ON DUPLICATE KEY UPDATE autor = :update_author, calificacion = :update_rating,
             comentario = :update_comment, actualizada_en = CURRENT_TIMESTAMP'
    );
    $author = mb_substr($username, 0, 80, 'UTF-8');
    $statement->execute([
        'user_id' => $userId,
        'branch_id' => $branchId,
        'author' => $author,
        'rating' => $rating,
        'comment' => $comment,
        'update_author' => $author,
        'update_rating' => $rating,
        'update_comment' => $comment,
    ]);
}

function reviews_branch_summaries(PDO $pdo, array $branchIds): array
{
    $summaries = [];
    $aggregate = $pdo->prepare(
        'SELECT COUNT(*) AS review_count, COALESCE(AVG(calificacion), 0) AS average_rating
         FROM resenas WHERE branch_id = :branch_id'
    );
    $recent = $pdo->prepare(
        'SELECT autor AS author, calificacion AS rating, comentario AS comment,
                actualizada_en AS updated_at
         FROM resenas WHERE branch_id = :branch_id
         ORDER BY actualizada_en DESC, id DESC LIMIT 3'
    );

    foreach (array_unique(array_filter(array_map('intval', $branchIds), static fn(int $id): bool => $id > 0)) as $branchId) {
        $aggregate->execute(['branch_id' => $branchId]);
        $stats = $aggregate->fetch(PDO::FETCH_ASSOC);
        $recent->execute(['branch_id' => $branchId]);
        $summaries[$branchId] = [
            'review_count' => (int) $stats['review_count'],
            'average_rating' => (float) $stats['average_rating'],
            'recent_reviews' => $recent->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    return $summaries;
}
