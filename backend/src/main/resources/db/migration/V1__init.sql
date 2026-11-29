CREATE TABLE newsgroups (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  description     VARCHAR(1024) NULL,
  posting_status  CHAR(1) NULL,
  subscribed      BOOLEAN NOT NULL DEFAULT FALSE,
  seeded_at       DATETIME(3) NULL,                                  -- T1
  server_low      BIGINT UNSIGNED NULL,
  server_high     BIGINT UNSIGNED NULL,
  server_count    BIGINT UNSIGNED NULL,
  high_water      BIGINT UNSIGNED NULL,
  needs_resync    BOOLEAN NOT NULL DEFAULT FALSE,
  last_synced_at  DATETIME(3) NULL,
  UNIQUE KEY uq_name (name),
  KEY ix_subscribed (subscribed, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE messages (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id      VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,   -- T5
  subject         VARCHAR(1024) NULL,
  subject_raw     VARCHAR(1024) NULL,
  from_name       VARCHAR(255) NULL,
  from_email      VARCHAR(255) NULL,
  from_raw        VARCHAR(512) NULL,
  posted_at       DATETIME NULL,
  date_raw        VARCHAR(128) NULL,
  bytes           BIGINT UNSIGNED NULL,
  line_count      INT UNSIGNED NULL,
  references_raw  TEXT NULL,
  parent_msg_id   VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NULL,       -- T5
  thread_root_id  BIGINT UNSIGNED NULL,
  is_phantom      BOOLEAN NOT NULL DEFAULT FALSE,
  threaded        BOOLEAN NOT NULL DEFAULT FALSE,                    -- T4
  UNIQUE KEY uq_message_id (message_id),
  KEY ix_thread (thread_root_id),
  KEY ix_parent (parent_msg_id),
  KEY ix_unthreaded (threaded, is_phantom, id)                       -- T4
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE group_articles (
  group_id        INT UNSIGNED NOT NULL,
  article_number  BIGINT UNSIGNED NOT NULL,
  message_pk      BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, article_number),
  KEY ix_message (message_pk),
  FOREIGN KEY (group_id)   REFERENCES newsgroups(id),
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB;

CREATE TABLE message_bodies (
  message_pk      BIGINT UNSIGNED PRIMARY KEY,
  headers_raw     MEDIUMTEXT NULL,
  body            MEDIUMTEXT NOT NULL,
  fetched_at      DATETIME(3) NOT NULL,
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE sync_ranges (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  group_id        INT UNSIGNED NOT NULL,
  range_low       BIGINT UNSIGNED NOT NULL,
  range_high      BIGINT UNSIGNED NOT NULL,
  status          ENUM('pending','in_progress','done','failed','dead') NOT NULL,   -- T2
  attempts        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME(3) NULL,                                  -- backoff
  articles_found  INT UNSIGNED NULL,
  last_error      VARCHAR(1024) NULL,
  updated_at      DATETIME(3) NOT NULL,
  UNIQUE KEY uq_range (group_id, range_low, range_high),
  KEY ix_group_low (group_id, range_low),
  KEY ix_status (status, group_id),
  FOREIGN KEY (group_id) REFERENCES newsgroups(id)
) ENGINE=InnoDB;

CREATE TABLE thread_groups (                                         -- T13
  group_id        INT UNSIGNED NOT NULL,
  thread_root_id  BIGINT UNSIGNED NOT NULL,
  message_count   INT UNSIGNED NOT NULL,
  last_posted_at  DATETIME NULL,
  last_message_pk BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (group_id, thread_root_id),
  KEY ix_activity (group_id, last_posted_at, thread_root_id),
  FOREIGN KEY (group_id) REFERENCES newsgroups(id)
) ENGINE=InnoDB;

CREATE TABLE read_state (
  message_pk      BIGINT UNSIGNED PRIMARY KEY,
  read_at         DATETIME(3) NOT NULL,
  starred         BOOLEAN NOT NULL DEFAULT FALSE,
  FOREIGN KEY (message_pk) REFERENCES messages(id)
) ENGINE=InnoDB;
