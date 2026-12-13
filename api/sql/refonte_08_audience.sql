-- ============================================================
-- Mesure d'audience sans cookie
-- À exécuter une fois dans phpMyAdmin. Sans effet si on la rejoue.
--
-- Un compteur par page et par jour (heure d'Haïti). Rien sur les visiteurs :
-- ni adresse IP, ni identifiant, ni navigateur.
-- ============================================================

CREATE TABLE IF NOT EXISTS audience_days (
    day    DATE NOT NULL,
    path   VARCHAR(180) NOT NULL,
    views  INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (day, path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
