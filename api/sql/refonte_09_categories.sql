-- ============================================================
-- Catégories du blog, gérées depuis l'administration
-- À exécuter une fois dans phpMyAdmin, après refonte_08_audience.sql.
-- Sans effet si on la rejoue.
-- ============================================================

SET NAMES utf8mb4;

-- slug : clé fixe, reprise dans blog_articles.type et dans les adresses
-- /blog/?type=... Elle ne change pas quand on renomme la catégorie.
CREATE TABLE IF NOT EXISTS blog_categories (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    slug        VARCHAR(60) NOT NULL,
    -- Sur un article : « Tutoriel »
    name        VARCHAR(60) NOT NULL,
    -- Pour un ensemble (filtres, newsletter) : « Tutoriels »
    plural      VARCHAR(60) NOT NULL,
    created_at  TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_blog_category_slug (slug),
    UNIQUE KEY uniq_blog_category_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Les deux catégories d'origine, seulement si la table est vide : rejouer le
-- script ne fait pas revenir une catégorie supprimée ou renommée.
INSERT INTO blog_categories (slug, name, plural)
SELECT d.slug, d.name, d.plural
FROM (
    SELECT 'actualite' AS slug, 'Actualité' AS name, 'Actualités' AS plural
    UNION ALL
    SELECT 'tutoriel', 'Tutoriel', 'Tutoriels'
) d
WHERE (SELECT COUNT(*) FROM blog_categories) = 0;

-- La liste n'est plus fixée par la structure. Les articles gardent leur valeur.
ALTER TABLE blog_articles MODIFY type VARCHAR(60) NOT NULL;

-- Les catégories choisies par chaque abonné, une ligne par choix.
CREATE TABLE IF NOT EXISTS newsletter_choices (
    subscriber_id  INT NOT NULL,
    category       VARCHAR(60) NOT NULL,
    PRIMARY KEY (subscriber_id, category),
    KEY idx_newsletter_choice_category (category),
    CONSTRAINT fk_newsletter_choice_subscriber FOREIGN KEY (subscriber_id) REFERENCES newsletter_subscribers (id) ON DELETE CASCADE,
    CONSTRAINT fk_newsletter_choice_category FOREIGN KEY (category) REFERENCES blog_categories (slug) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reprise des choix déjà faits, une seule fois. Les colonnes wants_actualite
-- et wants_tutoriel restent en place mais ne servent plus.
INSERT INTO newsletter_choices (subscriber_id, category)
SELECT d.subscriber_id, d.category
FROM (
    SELECT id AS subscriber_id, 'actualite' AS category FROM newsletter_subscribers WHERE wants_actualite = 1
    UNION ALL
    SELECT id, 'tutoriel' FROM newsletter_subscribers WHERE wants_tutoriel = 1
) d
WHERE (SELECT COUNT(*) FROM newsletter_choices) = 0;
