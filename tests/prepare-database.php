<?php

/**
 * Prepare an EMPTY test database for `php artisan migrate`.
 *
 * Pete reads the options table while it boots, so artisan cannot run until that
 * table exists. The Docker installer (pete_install.sh) creates the same placeholder.
 *
 *   DB_HOST=127.0.0.1 DB_DATABASE=pete_test DB_USERNAME=root DB_PASSWORD=... \
 *     php tests/prepare-database.php && php artisan migrate --force
 *
 * Refuses any database whose name does not contain "test".
 */

$database = (string) getenv('DB_DATABASE');

if (! str_contains($database, 'test')) {
    fwrite(STDERR, "Refusing to touch '{$database}': the test database's name must contain \"test\".\n");
    exit(1);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3306', $database),
    (string) getenv('DB_USERNAME'),
    (string) getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `options` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `option_name` VARCHAR(191) NOT NULL UNIQUE,
  `title` VARCHAR(191) NULL,
  `category` VARCHAR(191) NULL,
  `visible` VARCHAR(191) NULL,
  `option_value` LONGTEXT NULL,
  `option_date` DATETIME NULL,
  `version` VARCHAR(50) NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

echo "Test database {$database} is ready to migrate.\n";
