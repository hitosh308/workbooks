CREATE TABLE members (
    id INT PRIMARY KEY,
    active BOOLEAN NOT NULL DEFAULT TRUE CHECK (active IN (0,1))
) ENGINE=InnoDB;

CREATE TABLE qualifications (
    id INT PRIMARY KEY,
    stopped BOOLEAN NOT NULL DEFAULT FALSE CHECK (stopped IN (0,1))
) ENGINE=InnoDB;

CREATE TABLE exams (
    qualification_id INT NOT NULL,
    exam_id INT NOT NULL,
    stopped BOOLEAN NOT NULL DEFAULT FALSE CHECK (stopped IN (0,1)),
    PRIMARY KEY (qualification_id, exam_id),
    FOREIGN KEY (qualification_id) REFERENCES qualifications(id)
) ENGINE=InnoDB;

CREATE TABLE problems (
    qualification_id INT NOT NULL,
    problem_id INT NOT NULL,
    stopped BOOLEAN NOT NULL DEFAULT FALSE CHECK (stopped IN (0,1)),
    PRIMARY KEY (qualification_id, problem_id),
    FOREIGN KEY (qualification_id) REFERENCES qualifications(id)
) ENGINE=InnoDB;

CREATE TABLE versions (
    qualification_id INT NOT NULL,
    problem_id INT NOT NULL,
    version_no INT NOT NULL,
    correct_choice INT NOT NULL CHECK (correct_choice BETWEEN 1 AND 4),
    body VARCHAR(200) NOT NULL,
    stopped BOOLEAN NOT NULL DEFAULT FALSE CHECK (stopped IN (0,1)),
    PRIMARY KEY (qualification_id, problem_id, version_no),
    FOREIGN KEY (qualification_id, problem_id) REFERENCES problems(qualification_id, problem_id)
) ENGINE=InnoDB;

CREATE TABLE offerings (
    qualification_id INT NOT NULL,
    exam_id INT NOT NULL,
    problem_id INT NOT NULL,
    version_no INT NOT NULL,
    current_version BOOLEAN NOT NULL DEFAULT TRUE CHECK (current_version IN (0,1)),
    active_problem INT GENERATED ALWAYS AS (IF(current_version, problem_id, NULL)) STORED,
    stopped BOOLEAN NOT NULL DEFAULT FALSE CHECK (stopped IN (0,1)),
    PRIMARY KEY (qualification_id, exam_id, problem_id, version_no),
    UNIQUE (qualification_id, exam_id, active_problem),
    FOREIGN KEY (qualification_id, exam_id) REFERENCES exams(qualification_id, exam_id),
    FOREIGN KEY (qualification_id, problem_id, version_no) REFERENCES versions(qualification_id, problem_id, version_no)
) ENGINE=InnoDB;

CREATE TABLE learning_sessions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    member_id INT NOT NULL,
    qualification_id INT NOT NULL,
    exam_id INT NOT NULL,
    mode VARBINARY(8) NOT NULL CHECK (mode IN ('practice','test')),
    state VARBINARY(10) NOT NULL DEFAULT 'open' CHECK (state IN ('open','submitted')),
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE (id, member_id),
    UNIQUE (id, qualification_id, exam_id),
    FOREIGN KEY (member_id) REFERENCES members(id),
    FOREIGN KEY (qualification_id, exam_id) REFERENCES exams(qualification_id, exam_id)
) ENGINE=InnoDB;

CREATE TABLE slots (
    session_id BIGINT NOT NULL,
    slot_no INT NOT NULL,
    qualification_id INT NOT NULL,
    exam_id INT NOT NULL,
    problem_id INT NOT NULL,
    version_no INT NOT NULL,
    PRIMARY KEY (session_id, slot_no),
    UNIQUE (session_id, slot_no, qualification_id, exam_id, problem_id, version_no),
    FOREIGN KEY (session_id, qualification_id, exam_id) REFERENCES learning_sessions(id, qualification_id, exam_id),
    FOREIGN KEY (qualification_id, exam_id, problem_id, version_no)
        REFERENCES offerings(qualification_id, exam_id, problem_id, version_no)
) ENGINE=InnoDB;

CREATE TABLE drafts (
    session_id BIGINT NOT NULL,
    slot_no INT NOT NULL,
    choice INT NOT NULL CHECK (choice BETWEEN 1 AND 4),
    PRIMARY KEY (session_id, slot_no),
    FOREIGN KEY (session_id, slot_no) REFERENCES slots(session_id, slot_no)
) ENGINE=InnoDB;

CREATE TABLE answers (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    answer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    session_id BIGINT NOT NULL,
    member_id INT NOT NULL,
    slot_no INT NOT NULL,
    qualification_id INT NOT NULL,
    exam_id INT NOT NULL,
    problem_id INT NOT NULL,
    version_no INT NOT NULL,
    choice INT NOT NULL CHECK (choice BETWEEN 1 AND 4),
    correct BOOLEAN NOT NULL CHECK (correct IN (0,1)),
    revision INT UNSIGNED NOT NULL,
    answered_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (member_id, answer_id),
    UNIQUE (session_id, slot_no),
    INDEX latest_answer (member_id, qualification_id, problem_id, answered_at DESC, id DESC),
    FOREIGN KEY (session_id, member_id) REFERENCES learning_sessions(id, member_id),
    FOREIGN KEY (session_id, slot_no, qualification_id, exam_id, problem_id, version_no)
        REFERENCES slots(session_id, slot_no, qualification_id, exam_id, problem_id, version_no)
) ENGINE=InnoDB;

CREATE TABLE grades (
    session_id BIGINT PRIMARY KEY,
    effective INT UNSIGNED NOT NULL,
    correct INT UNSIGNED NOT NULL,
    CHECK (correct <= effective),
    FOREIGN KEY (session_id) REFERENCES learning_sessions(id)
) ENGINE=InnoDB;

CREATE TABLE preferences (
    member_id INT PRIMARY KEY,
    sequence_no INT UNSIGNED NOT NULL DEFAULT 0,
    question_count INT NOT NULL DEFAULT 10 CHECK (question_count BETWEEN 1 AND 100),
    FOREIGN KEY (member_id) REFERENCES members(id)
) ENGINE=InnoDB;

CREATE TABLE bookmarks (
    member_id INT NOT NULL,
    qualification_id INT NOT NULL,
    problem_id INT NOT NULL,
    PRIMARY KEY (member_id, qualification_id, problem_id),
    FOREIGN KEY (member_id) REFERENCES preferences(member_id),
    FOREIGN KEY (qualification_id, problem_id) REFERENCES problems(qualification_id, problem_id)
) ENGINE=InnoDB;

CREATE TABLE operations (
    member_id INT NOT NULL,
    operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARBINARY(16) NOT NULL CHECK (kind IN ('answer','draft','submit','bookmark','settings')),
    target_id BIGINT NOT NULL,
    request_hash BINARY(32) NOT NULL,
    result JSON DEFAULT NULL,
    processed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (member_id, operation_id),
    FOREIGN KEY (member_id) REFERENCES members(id)
) ENGINE=InnoDB;
