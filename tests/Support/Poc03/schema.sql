CREATE TABLE poc03_members (
    id VARCHAR(36) PRIMARY KEY
) ENGINE=InnoDB;

CREATE TABLE poc03_guests (
    id CHAR(64) PRIMARY KEY,
    expires_at BIGINT NOT NULL,
    revision BIGINT NOT NULL DEFAULT 0,
    records MEDIUMTEXT NOT NULL,
    row_revisions MEDIUMTEXT NOT NULL,
    member_id VARCHAR(36),
    FOREIGN KEY (member_id) REFERENCES poc03_members(id)
) ENGINE=InnoDB;

CREATE TABLE poc03_learning (
    member_id VARCHAR(36) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    id VARCHAR(36) NOT NULL,
    content TEXT NOT NULL,
    PRIMARY KEY (member_id, kind, id),
    FOREIGN KEY (member_id) REFERENCES poc03_members(id)
) ENGINE=InnoDB;

CREATE TABLE poc03_transfers (
    id CHAR(32) PRIMARY KEY,
    guest_id CHAR(64) NOT NULL,
    member_id VARCHAR(36) NOT NULL,
    revision BIGINT NOT NULL,
    manifest MEDIUMTEXT NOT NULL,
    digest CHAR(64) NOT NULL,
    completed_at BIGINT,
    cleaned_at BIGINT,
    result TEXT,
    FOREIGN KEY (guest_id) REFERENCES poc03_guests(id),
    FOREIGN KEY (member_id) REFERENCES poc03_members(id)
) ENGINE=InnoDB;

INSERT INTO poc03_members (id) VALUES ('sample-a'), ('sample-b');
