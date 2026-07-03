CREATE DATABASE IF NOT EXISTS netdiag_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE netdiag_ai;
CREATE TABLE IF NOT EXISTS diagnostic_jobs (
    id CHAR(36) NOT NULL PRIMARY KEY,
    mode VARCHAR(40) NOT NULL,
    target VARCHAR(255) NULL,
    cidr VARCHAR(64) NULL,
    resolver VARCHAR(255) NULL,
    use_ai TINYINT(1) NOT NULL DEFAULT 1,
    ports_json JSON NULL,
    udp_ports_json JSON NULL,
    options_json JSON NULL,
    prompt TEXT NULL,
    status ENUM('queued','running','done','failed','cancelled') NOT NULL DEFAULT 'queued',
    progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
    current_step VARCHAR(255) NULL,
    created_by_ip VARCHAR(64) NULL,
    result_json LONGTEXT NULL,
    ai_response MEDIUMTEXT NULL,
    error_text TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at TIMESTAMP NULL,
    finished_at TIMESTAMP NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_status_created (status, created_at), INDEX idx_mode_created (mode, created_at), INDEX idx_target (target), INDEX idx_cidr (cidr), INDEX idx_use_ai (use_ai)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS diagnostic_job_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    job_id CHAR(36) NOT NULL,
    level ENUM('info','warning','error','debug') NOT NULL DEFAULT 'info',
    message VARCHAR(500) NOT NULL,
    context_json JSON NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_job_created (job_id, created_at),
    CONSTRAINT fk_job_events_job FOREIGN KEY (job_id) REFERENCES diagnostic_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
