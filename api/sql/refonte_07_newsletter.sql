-- ============================================================
-- Newsletter du blog (CDC v1.5, point 19)
-- À exécuter une fois dans phpMyAdmin, après refonte_06_blog.sql.
-- Sans effet si on la rejoue.
--
-- Dates en heure universelle (UTC), comme le blog.
-- ============================================================

SET NAMES utf8mb4;

-- Un abonné n'est actif qu'après avoir cliqué le lien de confirmation.
-- Le jeton sert aux liens de chaque e-mail (confirmer, choisir, se désabonner) :
-- il doit donc rester lisible, contrairement au jeton du mot de passe.
CREATE TABLE IF NOT EXISTS newsletter_subscribers (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    email              VARCHAR(100) NOT NULL,
    wants_actualite    TINYINT(1) NOT NULL DEFAULT 1,
    wants_tutoriel     TINYINT(1) NOT NULL DEFAULT 1,
    status             ENUM('pending','active','unsubscribed') NOT NULL DEFAULT 'pending',
    token              CHAR(64) NOT NULL,
    confirm_sent_at    DATETIME NULL,
    confirm_expires_at DATETIME NULL,
    confirmed_at       DATETIME NULL,
    unsubscribed_at    DATETIME NULL,
    created_at         TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_newsletter_email (email),
    UNIQUE KEY uniq_newsletter_token (token),
    KEY idx_newsletter_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Un article ne part qu'une fois : une ligne par article.
CREATE TABLE IF NOT EXISTS newsletter_sends (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    article_id   INT NOT NULL,
    status       ENUM('running','done') NOT NULL DEFAULT 'running',
    started_at   DATETIME NOT NULL,
    finished_at  DATETIME NULL,
    UNIQUE KEY uniq_newsletter_send_article (article_id),
    CONSTRAINT fk_newsletter_send_article FOREIGN KEY (article_id) REFERENCES blog_articles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Une ligne par e-mail tenté. Elle est écrite avant l'envoi : un envoi
-- interrompu reprend sans doublon, et sent_at compte dans le plafond du jour.
CREATE TABLE IF NOT EXISTS newsletter_deliveries (
    send_id        INT NOT NULL,
    subscriber_id  INT NOT NULL,
    status         ENUM('sending','sent','failed') NOT NULL DEFAULT 'sending',
    sent_at        DATETIME NOT NULL,
    PRIMARY KEY (send_id, subscriber_id),
    KEY idx_newsletter_sent_at (sent_at),
    CONSTRAINT fk_newsletter_delivery_send FOREIGN KEY (send_id) REFERENCES newsletter_sends (id) ON DELETE CASCADE,
    CONSTRAINT fk_newsletter_delivery_subscriber FOREIGN KEY (subscriber_id) REFERENCES newsletter_subscribers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
