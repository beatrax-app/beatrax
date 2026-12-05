<?php

declare(strict_types=1);

// Empty on purpose, so the corpus lookup stays deterministic. Fill it only with
// invented rows: a bank export identifies a person even after the names are gone.

return [
    'transactions' => [],
    'expected' => [
        'series_count' => 0,
        'TODO_REAL_FIXTURE' => true,
    ],
];
