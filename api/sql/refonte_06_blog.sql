-- ============================================================
-- DevDynamics Blog (CDC v1.4, point 18)
-- À exécuter une fois dans phpMyAdmin. Sans effet si on la rejoue.
--
-- Deux tables : les articles, et les liens de réinitialisation du mot de
-- passe. L'ancienne table blog_posts a été supprimée par refonte_04 et
-- n'est pas reprise.
-- ============================================================

SET NAMES utf8mb4;

-- Les dates (publish_at, expires_at...) sont en heure universelle (UTC).
-- L'administration les saisit et les affiche à l'heure d'Haïti.
CREATE TABLE IF NOT EXISTS blog_articles (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    -- Adresse courte, fixée à la première publication : un lien déjà partagé
    -- ne doit jamais casser. Vide tant que l'article n'a jamais été publié.
    slug         VARCHAR(140) NULL,
    title        VARCHAR(200) NOT NULL,
    type         ENUM('actualite','tutoriel') NOT NULL DEFAULT 'actualite',
    summary      VARCHAR(300) NOT NULL DEFAULT '',
    cover_url    VARCHAR(500) NULL,
    content      MEDIUMTEXT NOT NULL,
    project_id   INT NULL,
    author_id    INT NULL,
    -- Le nom reste affiché si le compte de l'auteur est supprimé
    author_name  VARCHAR(255) NOT NULL,
    -- « Programmé » n'est pas un état enregistré : c'est un article publié
    -- dont publish_at n'est pas encore atteinte. Aucune tâche planifiée.
    status       ENUM('draft','submitted','returned','published','hidden') NOT NULL DEFAULT 'draft',
    publish_at   DATETIME NULL,
    review_note  TEXT NULL,
    created_at   TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_blog_slug (slug),
    KEY idx_blog_visible (status, publish_at),
    KEY idx_blog_author (author_id),
    KEY idx_blog_project (project_id),
    CONSTRAINT fk_blog_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE SET NULL,
    CONSTRAINT fk_blog_author FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Le lien envoyé par e-mail porte un jeton ; seule son empreinte est gardée.
-- Valable une heure et une seule fois.
CREATE TABLE IF NOT EXISTS password_resets (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    token_hash  CHAR(64) NOT NULL,
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_reset_token (token_hash),
    KEY idx_reset_user (user_id),
    CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
