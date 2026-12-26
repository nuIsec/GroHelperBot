<?php

declare(strict_types=1);

return [
    'name' => '006_create_mandatory_sub_acks',
    'up' => static function (\PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `mandatory_sub_acks` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` BIGINT NOT NULL,
                `sub_id` BIGINT UNSIGNED NOT NULL,
                `acked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_msub_ack_user_sub` (`user_id`, `sub_id`),
                KEY `idx_msub_ack_sub` (`sub_id`),
                CONSTRAINT `fk_msub_ack_sub`
                    FOREIGN KEY (`sub_id`) REFERENCES `mandatory_subscriptions` (`id`)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    },
];
