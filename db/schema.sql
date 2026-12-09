CREATE TABLE IF NOT EXISTS settings (
    name VARCHAR(40) PRIMARY KEY,
    value TEXT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL UNIQUE,
    label VARCHAR(100) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS articles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    media_kind ENUM('none','image','video','link') NOT NULL DEFAULT 'none',
    media_url VARCHAR(2048) NULL,
    state ENUM('draft','pending','published','rejected') NOT NULL DEFAULT 'draft',
    is_demo BOOLEAN NOT NULL DEFAULT TRUE,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT articles_category_fk FOREIGN KEY (category_id) REFERENCES categories (id),
    INDEX public_articles_idx (state, id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS article_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    article_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    actor VARCHAR(24) NOT NULL,
    action VARCHAR(24) NOT NULL,
    logged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (article_id) REFERENCES articles (id),
    UNIQUE (article_id, version)
) ENGINE=InnoDB;

INSERT IGNORE INTO categories (slug, label) VALUES
    ('announcements','平台公告'),('events','赛事活动'),('guidance','健身指导'),
    ('district','区级服务'),('party','党建与全民健身'),('university','高校AI体育');

CREATE TABLE IF NOT EXISTS service_slots (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('event','venue') NOT NULL,
    title VARCHAR(180) NOT NULL,
    starts_at DATETIME NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    INDEX (kind, starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS service_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slot_id BIGINT UNSIGNED NOT NULL,
    applicant VARCHAR(80) NOT NULL,
    lookup_hash CHAR(64) NOT NULL UNIQUE,
    state ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (slot_id) REFERENCES service_slots (id),
    INDEX (slot_id, state)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS coach_profiles (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_name VARCHAR(80) NOT NULL,
    district VARCHAR(20) NOT NULL,
    specialty VARCHAR(160) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT FALSE,
    INDEX (active, district)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS coach_points (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    coach_id BIGINT UNSIGNED NOT NULL,
    reference_code VARCHAR(80) NOT NULL,
    delta INT NOT NULL,
    reason VARCHAR(160) NOT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (coach_id) REFERENCES coach_profiles(id),
    UNIQUE (coach_id, reference_code)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_records (
    request_id BIGINT UNSIGNED PRIMARY KEY,
    checked_in_at DATETIME NOT NULL,
    result_text VARCHAR(160) NULL,
    FOREIGN KEY (request_id) REFERENCES service_requests(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS district_staff (
    username VARCHAR(64) PRIMARY KEY,
    district VARCHAR(20) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    enabled BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS party_activity_slots (
    slot_id BIGINT UNSIGNED PRIMARY KEY,
    FOREIGN KEY (slot_id) REFERENCES service_slots(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS venue_resources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(180) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS venue_schedule (
    slot_id BIGINT UNSIGNED PRIMARY KEY,
    venue_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    FOREIGN KEY (slot_id) REFERENCES service_slots(id),
    FOREIGN KEY (venue_id) REFERENCES venue_resources(id),
    INDEX (venue_id, starts_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS coach_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    coach_id BIGINT UNSIGNED NOT NULL,
    district VARCHAR(20) NOT NULL,
    title VARCHAR(180) NOT NULL,
    details VARCHAR(500) NOT NULL,
    scheduled_at DATETIME NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    state ENUM('assigned','accepted','declined','reported','completed','cancelled') NOT NULL DEFAULT 'assigned',
    report VARCHAR(500) NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (coach_id) REFERENCES coach_profiles(id),
    INDEX (district, state, id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS signup_rate (
    source_hash BINARY(32) PRIMARY KEY,
    window_start BIGINT UNSIGNED NOT NULL,
    used INT UNSIGNED NOT NULL,
    INDEX (window_start)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS signup_receipts (
    identity_hash BINARY(32) PRIMARY KEY,
    request_id BIGINT UNSIGNED NULL,
    form_hash BINARY(32) NULL,
    FOREIGN KEY (request_id) REFERENCES service_requests(id)
) ENGINE=InnoDB;
