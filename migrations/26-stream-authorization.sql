-- Un stream ne lit les dons d'une association que si celle-ci l'a autorisé, même quand elle est déjà connectée
ALTER TABLE {prefix}charity_stream ADD COLUMN is_authorized TINYINT(1) NOT NULL DEFAULT 0;

-- Les streams existants gardent leur accès quand leur association est déjà connectée
UPDATE {prefix}charity_stream c
INNER JOIN {prefix}access_token_partner_organization t ON t.organization_slug = c.organization_slug
SET c.is_authorized = 1, c.last_update = c.last_update;

-- Associations liées à un utilisateur : il peut y créer d'autres streams sans nouvelle autorisation
CREATE TABLE {prefix}user_organization (
    id_user INT NOT NULL,
    organization_slug VARCHAR(255) NOT NULL,
    creation_date DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id_user, organization_slug),
    CONSTRAINT fk_{prefix}users_id_user_organization FOREIGN KEY (id_user) REFERENCES {prefix}users(id) ON DELETE CASCADE
);

-- Les propriétaires des streams existants sont déjà liés à leur association
INSERT INTO {prefix}user_organization (id_user, organization_slug)
SELECT DISTINCT r.id_user, LOWER(c.organization_slug)
FROM {prefix}user_right r
INNER JOIN {prefix}charity_stream c ON c.id = r.id_charity_stream
WHERE r.is_owner = 1 AND c.is_authorized = 1;

-- Stream à autoriser à la fin du parcours OAuth lancé depuis son lien « Autoriser »
ALTER TABLE {prefix}authorization_code ADD COLUMN charity_stream_guid CHAR(32) NULL;
