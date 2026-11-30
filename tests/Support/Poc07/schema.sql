CREATE TABLE members (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    google_sub VARBINARY(255) NOT NULL UNIQUE,
    email VARCHAR(254) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE member_data (
    member_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('answer','study','exam','bookmark','settings','progress','consent','migration') NOT NULL,
    payload TEXT NOT NULL,
    PRIMARY KEY (member_id, kind),
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE sessions (
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    kind ENUM('member','guest','admin','login') NOT NULL,
    member_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    CHECK ((kind IN ('member','login')) = (member_id IS NOT NULL)),
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE member_cache (
    member_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    payload TEXT NOT NULL,
    FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE
) ENGINE=InnoDB;
CREATE TABLE reports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    content_id INT UNSIGNED NOT NULL,
    category ENUM('typo','wrong_answer','other') NOT NULL,
    resolution ENUM('open','fixed','dismissed') NOT NULL,
    report_text TEXT,
    response_text TEXT,
    FOREIGN KEY (member_id) REFERENCES members(id)
) ENGINE=InnoDB;
