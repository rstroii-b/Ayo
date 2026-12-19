-- Tokens push natifs (FCM Android / APNs iOS) — lot P1 panier + push natif.
-- Équivalent natif de push_subscriptions (Web Push) : un token par appareil,
-- rattaché à l'utilisateur connecté. Les tokens invalides sont purgés à l'envoi.
CREATE TABLE device_tokens (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     BIGINT UNSIGNED NOT NULL,
  platform    ENUM('android','ios') NOT NULL,
  token       VARCHAR(512) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_device_token (token(255)),
  KEY ix_device_tokens_user (user_id),
  CONSTRAINT fk_device_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
