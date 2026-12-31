-- /db/migrations/20261231120000_church_reports.sql
--
-- Church Reports (AGENTS.md "Church Reports"): the monthly and yearly report
-- for the Headquarters. One report per period.
--   figures  JSON, what the app counted when the report was made or refreshed
--   edits    JSON, only what somebody typed over those figures by hand
--   words    JSON, headings, paragraphs and which sections are shown
--   version  goes up by one on every save, so two editors never overwrite
--            each other
-- church_report_ai_requests is the AI meter: never the text, only the size.
-- Safe to run twice.

CREATE TABLE IF NOT EXISTS church_reports (
    id INT NOT NULL AUTO_INCREMENT,
    kind VARCHAR(8) NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    figures LONGTEXT NOT NULL,
    edits LONGTEXT NULL,
    words LONGTEXT NULL,
    figures_at DATETIME NOT NULL,
    version INT NOT NULL DEFAULT 1,
    created_by INT NULL DEFAULT NULL,
    updated_by INT NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_church_reports_period (kind, starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS church_report_ai_requests (
    id INT NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    report_id INT NOT NULL,
    total_tokens INT NOT NULL DEFAULT 0,
    ok TINYINT(1) NOT NULL DEFAULT 0,
    failure VARCHAR(20) NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY ix_church_report_ai_day (created_at),
    KEY ix_church_report_ai_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
