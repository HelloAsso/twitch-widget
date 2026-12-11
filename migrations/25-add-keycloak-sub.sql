-- Identifiant stable (claim `sub`) du compte HelloAsso (Keycloak) rattaché à l'utilisateur.
-- Un `sub` fédéré ressemble à `f:<id du composant>:<id HelloAsso>` : 255 caractères laissent de la marge.
-- NULL = compte jamais connecté via « Se connecter avec HelloAsso ».
ALTER TABLE {prefix}users ADD COLUMN keycloak_sub VARCHAR(255) NULL DEFAULT NULL AFTER email_verified;
CREATE UNIQUE INDEX ux_{prefix}users_keycloak_sub ON {prefix}users (keycloak_sub);
