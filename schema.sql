-- ============================================================
-- E-Learning Platform — Full Database Schema
-- Engine: MySQL 8.0+ / MariaDB 10.6+
-- Charset: utf8mb4 / Collation: utf8mb4_unicode_ci
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

-- ────────────────────────────────────────────────────────────
-- USERS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    uuid            CHAR(36)        NOT NULL,
    role            ENUM('admin','instructor','student') NOT NULL DEFAULT 'student',
    first_name      VARCHAR(80)     NOT NULL,
    last_name       VARCHAR(80)     NOT NULL,
    email           VARCHAR(191)    NOT NULL,
    password_hash   VARCHAR(255)    NOT NULL,
    avatar          VARCHAR(500)    NULL,
    bio             TEXT            NULL,
    phone           VARCHAR(30)     NULL,
    country         CHAR(2)         NULL COMMENT 'ISO 3166-1 alpha-2',
    timezone        VARCHAR(60)     NOT NULL DEFAULT 'UTC',
    language        CHAR(5)         NOT NULL DEFAULT 'en',
    is_verified     TINYINT(1)      NOT NULL DEFAULT 0,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    email_verify_token  VARCHAR(128) NULL,
    password_reset_token VARCHAR(128) NULL,
    password_reset_expiry DATETIME  NULL,
    last_login_at   DATETIME        NULL,
    login_attempts  TINYINT         NOT NULL DEFAULT 0,
    locked_until    DATETIME        NULL,
    two_factor_enabled    TINYINT(1)   NOT NULL DEFAULT 0,
    two_factor_code       VARCHAR(255) NULL COMMENT 'Hashed OTP',
    two_factor_expires_at DATETIME     NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_uuid  (uuid),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role        (role),
    KEY idx_users_is_active   (is_active),
    KEY idx_users_deleted_at  (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- REFRESH TOKENS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS refresh_tokens (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  VARCHAR(255) NOT NULL,
    expires_at  DATETIME     NOT NULL,
    revoked     TINYINT(1)   NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rt_user_id (user_id),
    KEY idx_rt_token   (token_hash(64)),
    CONSTRAINT fk_rt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- INSTRUCTOR PROFILES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS instructor_profiles (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id             INT UNSIGNED NOT NULL,
    headline            VARCHAR(200) NULL,
    expertise           TEXT         NULL COMMENT 'JSON array of skill tags',
    website_url         VARCHAR(300) NULL,
    linkedin_url        VARCHAR(300) NULL,
    twitter_url         VARCHAR(300) NULL,
    youtube_url         VARCHAR(300) NULL,
    payout_method       ENUM('bank','paypal','stripe') NULL,
    payout_details      TEXT         NULL COMMENT 'Encrypted JSON',
    total_earnings      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    pending_payout      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    approval_status     ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    approval_note       TEXT         NULL,
    approved_at         DATETIME     NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ip_user_id (user_id),
    CONSTRAINT fk_ip_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- CATEGORIES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS categories (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    parent_id   INT UNSIGNED NULL,
    name        VARCHAR(100) NOT NULL,
    slug        VARCHAR(120) NOT NULL,
    description TEXT         NULL,
    icon        VARCHAR(200) NULL,
    sort_order  SMALLINT     NOT NULL DEFAULT 0,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cat_slug (slug),
    KEY idx_cat_parent (parent_id),
    CONSTRAINT fk_cat_parent FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- COURSES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS courses (
    id                  INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    uuid                CHAR(36)        NOT NULL,
    instructor_id       INT UNSIGNED    NOT NULL,
    category_id         INT UNSIGNED    NULL,
    title               VARCHAR(200)    NOT NULL,
    slug                VARCHAR(220)    NOT NULL,
    subtitle            VARCHAR(300)    NULL,
    description         LONGTEXT        NULL,
    outcomes            TEXT            NULL COMMENT 'JSON array of learning outcomes',
    requirements        TEXT            NULL COMMENT 'JSON array of prerequisites',
    target_audience     TEXT            NULL,
    level               ENUM('beginner','intermediate','advanced','all') NOT NULL DEFAULT 'all',
    language            CHAR(5)         NOT NULL DEFAULT 'en',
    thumbnail           VARCHAR(500)    NULL,
    promo_video         VARCHAR(500)    NULL,
    price               DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    discounted_price    DECIMAL(10,2)   NULL,
    discount_expiry     DATETIME        NULL,
    currency            CHAR(3)         NOT NULL DEFAULT 'USD',
    status              ENUM('draft','pending_review','published','archived') NOT NULL DEFAULT 'draft',
    is_free             TINYINT(1)      NOT NULL DEFAULT 0,
    is_featured         TINYINT(1)      NOT NULL DEFAULT 0,
    certificate_enabled TINYINT(1)      NOT NULL DEFAULT 1,
    passing_score       TINYINT         NOT NULL DEFAULT 70 COMMENT 'Percentage to pass',
    total_duration_sec  INT             NOT NULL DEFAULT 0,
    total_lessons       SMALLINT        NOT NULL DEFAULT 0,
    total_enrolled      INT             NOT NULL DEFAULT 0,
    avg_rating          DECIMAL(3,2)    NOT NULL DEFAULT 0.00,
    total_ratings       INT             NOT NULL DEFAULT 0,
    published_at        DATETIME        NULL,
    review_note         TEXT            NULL,
    reviewed_by         INT UNSIGNED    NULL,
    reviewed_at         DATETIME        NULL,
    created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_courses_uuid (uuid),
    UNIQUE KEY uq_courses_slug (slug),
    KEY idx_courses_instructor (instructor_id),
    KEY idx_courses_category   (category_id),
    KEY idx_courses_status     (status),
    KEY idx_courses_featured   (is_featured),
    KEY idx_courses_deleted    (deleted_at),
    FULLTEXT KEY ft_courses (title, subtitle, description),
    CONSTRAINT fk_courses_instructor FOREIGN KEY (instructor_id) REFERENCES users(id),
    CONSTRAINT fk_courses_category   FOREIGN KEY (category_id)   REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- COURSE TAGS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS tags (
    id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name    VARCHAR(60)  NOT NULL,
    slug    VARCHAR(70)  NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tags_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_tags (
    course_id INT UNSIGNED NOT NULL,
    tag_id    INT UNSIGNED NOT NULL,
    PRIMARY KEY (course_id, tag_id),
    CONSTRAINT fk_ct_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_ct_tag    FOREIGN KEY (tag_id)    REFERENCES tags(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- SECTIONS (course chapters)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS sections (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(200) NOT NULL,
    description TEXT         NULL,
    sort_order  SMALLINT     NOT NULL DEFAULT 0,
    is_free     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Preview section without enrollment',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_sections_course (course_id),
    CONSTRAINT fk_sections_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- LESSONS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS lessons (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    section_id      INT UNSIGNED    NOT NULL,
    course_id       INT UNSIGNED    NOT NULL,
    title           VARCHAR(200)    NOT NULL,
    slug            VARCHAR(220)    NOT NULL,
    type            ENUM('video','article','quiz','assignment','live') NOT NULL DEFAULT 'video',
    content         LONGTEXT        NULL COMMENT 'Article HTML / quiz JSON',
    video_url       VARCHAR(500)    NULL,
    video_provider  ENUM('local','youtube','vimeo','bunny') NULL,
    video_key       VARCHAR(300)    NULL COMMENT 'CDN/provider key',
    duration_sec    INT             NOT NULL DEFAULT 0,
    sort_order      SMALLINT        NOT NULL DEFAULT 0,
    is_free         TINYINT(1)      NOT NULL DEFAULT 0,
    is_published    TINYINT(1)      NOT NULL DEFAULT 1,
    resources       TEXT            NULL COMMENT 'JSON array of downloadable resources',
    transcript      LONGTEXT        NULL,
    captions        TEXT            NULL COMMENT 'JSON array {lang, url}',
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_lessons_section (section_id),
    KEY idx_lessons_course  (course_id),
    CONSTRAINT fk_lessons_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE,
    CONSTRAINT fk_lessons_course  FOREIGN KEY (course_id)  REFERENCES courses(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- QUIZZES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS quizzes (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    lesson_id       INT UNSIGNED NOT NULL,
    course_id       INT UNSIGNED NOT NULL,
    title           VARCHAR(200) NOT NULL,
    description     TEXT         NULL,
    time_limit_min  SMALLINT     NULL COMMENT 'NULL = unlimited',
    passing_score   TINYINT      NOT NULL DEFAULT 70,
    max_attempts    TINYINT      NOT NULL DEFAULT 3,
    shuffle_questions TINYINT(1) NOT NULL DEFAULT 1,
    show_answers    TINYINT(1)   NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_quiz_lesson (lesson_id),
    CONSTRAINT fk_quiz_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quiz_questions (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    quiz_id     INT UNSIGNED NOT NULL,
    question    TEXT         NOT NULL,
    type        ENUM('single','multiple','true_false','short_answer') NOT NULL DEFAULT 'single',
    options     TEXT         NULL COMMENT 'JSON array of {id, text}',
    correct     TEXT         NOT NULL COMMENT 'JSON: correct option id(s) or text',
    explanation TEXT         NULL,
    points      TINYINT      NOT NULL DEFAULT 1,
    sort_order  SMALLINT     NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_qq_quiz (quiz_id),
    CONSTRAINT fk_qq_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quiz_attempts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    quiz_id     INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    answers     LONGTEXT     NULL COMMENT 'JSON: {question_id: answer}',
    score       DECIMAL(5,2) NOT NULL DEFAULT 0,
    passed      TINYINT(1)   NOT NULL DEFAULT 0,
    time_taken_sec INT       NULL,
    started_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_at DATETIME    NULL,
    PRIMARY KEY (id),
    KEY idx_qa_quiz (quiz_id),
    KEY idx_qa_user (user_id),
    CONSTRAINT fk_qa_quiz FOREIGN KEY (quiz_id) REFERENCES quizzes(id) ON DELETE CASCADE,
    CONSTRAINT fk_qa_user FOREIGN KEY (user_id) REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- ASSIGNMENTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS assignments (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    lesson_id       INT UNSIGNED NOT NULL,
    course_id       INT UNSIGNED NOT NULL,
    title           VARCHAR(200) NOT NULL,
    instructions    LONGTEXT     NULL,
    due_date        DATETIME     NULL,
    max_score       SMALLINT     NOT NULL DEFAULT 100,
    allow_file_upload TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_asgn_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignment_submissions (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id   INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    content         LONGTEXT     NULL,
    file_path       VARCHAR(500) NULL,
    score           SMALLINT     NULL,
    feedback        TEXT         NULL,
    graded_by       INT UNSIGNED NULL,
    graded_at       DATETIME     NULL,
    submitted_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_as_assignment (assignment_id),
    KEY idx_as_user       (user_id),
    CONSTRAINT fk_as_assignment FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
    CONSTRAINT fk_as_user       FOREIGN KEY (user_id)       REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- ENROLLMENTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS enrollments (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED    NOT NULL,
    course_id       INT UNSIGNED    NOT NULL,
    status          ENUM('active','completed','cancelled') NOT NULL DEFAULT 'active',
    progress_pct    DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
    enrolled_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at    DATETIME        NULL,
    last_accessed   DATETIME        NULL,
    expiry_date     DATETIME        NULL COMMENT 'NULL = lifetime access',
    payment_id      INT UNSIGNED    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_enrollment (user_id, course_id),
    KEY idx_enroll_course  (course_id),
    KEY idx_enroll_status  (status),
    CONSTRAINT fk_enroll_user   FOREIGN KEY (user_id)   REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_enroll_course FOREIGN KEY (course_id) REFERENCES courses(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- LESSON PROGRESS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS lesson_progress (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    lesson_id       INT UNSIGNED NOT NULL,
    course_id       INT UNSIGNED NOT NULL,
    is_completed    TINYINT(1)   NOT NULL DEFAULT 0,
    watch_time_sec  INT          NOT NULL DEFAULT 0,
    last_position   INT          NOT NULL DEFAULT 0 COMMENT 'Video seek position in seconds',
    completed_at    DATETIME     NULL,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lp_user_lesson (user_id, lesson_id),
    KEY idx_lp_course (course_id),
    CONSTRAINT fk_lp_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    CONSTRAINT fk_lp_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- PAYMENTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS payments (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    uuid            CHAR(36)        NOT NULL,
    user_id         INT UNSIGNED    NOT NULL,
    course_id       INT UNSIGNED    NULL,
    coupon_id       INT UNSIGNED    NULL,
    gateway         ENUM('stripe','paypal','bank_transfer','free') NOT NULL,
    gateway_txn_id  VARCHAR(200)    NULL,
    gateway_ref     VARCHAR(200)    NULL,
    amount          DECIMAL(10,2)   NOT NULL,
    platform_fee    DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
    instructor_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency        CHAR(3)         NOT NULL DEFAULT 'USD',
    status          ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'pending',
    refund_reason   TEXT            NULL,
    refunded_at     DATETIME        NULL,
    metadata        TEXT            NULL COMMENT 'JSON: gateway response snapshot',
    paid_at         DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payments_uuid (uuid),
    KEY idx_payments_user   (user_id),
    KEY idx_payments_course (course_id),
    KEY idx_payments_status (status),
    CONSTRAINT fk_pay_user   FOREIGN KEY (user_id)   REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pay_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- COUPONS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS coupons (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    code            VARCHAR(50)     NOT NULL,
    type            ENUM('percentage','fixed') NOT NULL DEFAULT 'percentage',
    value           DECIMAL(10,2)   NOT NULL,
    min_order       DECIMAL(10,2)   NULL,
    max_uses        INT             NULL,
    uses_count      INT             NOT NULL DEFAULT 0,
    per_user_limit  TINYINT         NOT NULL DEFAULT 1,
    course_id       INT UNSIGNED    NULL COMMENT 'NULL = applies to all courses',
    instructor_id   INT UNSIGNED    NULL,
    starts_at       DATETIME        NULL,
    expires_at      DATETIME        NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_coupon_code (code),
    KEY idx_coupon_course (course_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- REVIEWS & RATINGS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS reviews (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    rating      TINYINT      NOT NULL COMMENT '1-5',
    title       VARCHAR(150) NULL,
    body        TEXT         NULL,
    is_approved TINYINT(1)   NOT NULL DEFAULT 1,
    instructor_reply TEXT    NULL,
    replied_at  DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_review (course_id, user_id),
    KEY idx_review_course (course_id),
    CONSTRAINT fk_review_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_review_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- CERTIFICATES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS certificates (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid            CHAR(36)     NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    course_id       INT UNSIGNED NOT NULL,
    enrollment_id   INT UNSIGNED NOT NULL,
    certificate_number VARCHAR(50) NOT NULL,
    file_path       VARCHAR(500) NULL,
    issued_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME     NULL,
    revoked         TINYINT(1)   NOT NULL DEFAULT 0,
    revoke_reason   TEXT         NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cert_uuid   (uuid),
    UNIQUE KEY uq_cert_number (certificate_number),
    UNIQUE KEY uq_cert_enroll (enrollment_id),
    KEY idx_cert_user   (user_id),
    KEY idx_cert_course (course_id),
    CONSTRAINT fk_cert_user       FOREIGN KEY (user_id)       REFERENCES users(id)       ON DELETE CASCADE,
    CONSTRAINT fk_cert_course     FOREIGN KEY (course_id)     REFERENCES courses(id)     ON DELETE CASCADE,
    CONSTRAINT fk_cert_enrollment FOREIGN KEY (enrollment_id) REFERENCES enrollments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- WISHLISTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS wishlists (
    user_id     INT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    added_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, course_id),
    CONSTRAINT fk_wl_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    CONSTRAINT fk_wl_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- NOTES (student in-lesson notes)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS notes (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    lesson_id   INT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    content     TEXT         NOT NULL,
    timestamp_sec INT        NULL COMMENT 'Video position when note was taken',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notes_user   (user_id),
    KEY idx_notes_lesson (lesson_id),
    CONSTRAINT fk_notes_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    CONSTRAINT fk_notes_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- ANNOUNCEMENTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS announcements (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    author_id   INT UNSIGNED NOT NULL,
    title       VARCHAR(200) NOT NULL,
    body        LONGTEXT     NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ann_course (course_id),
    CONSTRAINT fk_ann_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- Q&A (course discussion)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS questions (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id   INT UNSIGNED NOT NULL,
    lesson_id   INT UNSIGNED NULL,
    user_id     INT UNSIGNED NOT NULL,
    title       VARCHAR(300) NOT NULL,
    body        TEXT         NOT NULL,
    is_answered TINYINT(1)   NOT NULL DEFAULT 0,
    vote_count  INT          NOT NULL DEFAULT 0,
    view_count  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_q_course (course_id),
    KEY idx_q_lesson (lesson_id),
    CONSTRAINT fk_q_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_q_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS answers (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id INT UNSIGNED NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    body        TEXT         NOT NULL,
    is_accepted TINYINT(1)   NOT NULL DEFAULT 0,
    vote_count  INT          NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ans_question (question_id),
    CONSTRAINT fk_ans_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE,
    CONSTRAINT fk_ans_user     FOREIGN KEY (user_id)     REFERENCES users(id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- NOTIFICATIONS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS notifications (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    type        VARCHAR(60)  NOT NULL,
    title       VARCHAR(200) NOT NULL,
    body        TEXT         NULL,
    data        TEXT         NULL COMMENT 'JSON payload',
    is_read     TINYINT(1)   NOT NULL DEFAULT 0,
    read_at     DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notif_user (user_id),
    KEY idx_notif_read (is_read),
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- ANALYTICS EVENTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS analytics_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED    NULL,
    session_id  VARCHAR(80)     NULL,
    event_type  VARCHAR(80)     NOT NULL,
    entity_type VARCHAR(60)     NULL,
    entity_id   INT UNSIGNED    NULL,
    properties  TEXT            NULL COMMENT 'JSON',
    ip_address  VARCHAR(45)     NULL,
    user_agent  VARCHAR(500)    NULL,
    referrer    VARCHAR(500)    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ae_user    (user_id),
    KEY idx_ae_event   (event_type),
    KEY idx_ae_entity  (entity_type, entity_id),
    KEY idx_ae_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- PAYOUT REQUESTS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS payout_requests (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    instructor_id   INT UNSIGNED    NOT NULL,
    amount          DECIMAL(12,2)   NOT NULL,
    status          ENUM('pending','processing','paid','rejected') NOT NULL DEFAULT 'pending',
    payout_method   ENUM('bank','paypal','stripe') NOT NULL,
    payout_details  TEXT            NULL,
    admin_note      TEXT            NULL,
    processed_by    INT UNSIGNED    NULL,
    processed_at    DATETIME        NULL,
    requested_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_pr_instructor (instructor_id),
    CONSTRAINT fk_pr_instructor FOREIGN KEY (instructor_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- LIVE SESSIONS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS live_sessions (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    course_id       INT UNSIGNED NOT NULL,
    instructor_id   INT UNSIGNED NOT NULL,
    title           VARCHAR(200) NOT NULL,
    description     TEXT         NULL,
    meeting_url     VARCHAR(500) NULL,
    meeting_id      VARCHAR(200) NULL,
    provider        ENUM('zoom','google_meet','jitsi','custom') NULL,
    scheduled_at    DATETIME     NOT NULL,
    duration_min    SMALLINT     NOT NULL DEFAULT 60,
    is_recorded     TINYINT(1)   NOT NULL DEFAULT 0,
    recording_url   VARCHAR(500) NULL,
    status          ENUM('scheduled','live','completed','cancelled') NOT NULL DEFAULT 'scheduled',
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ls_course      (course_id),
    KEY idx_ls_instructor  (instructor_id),
    KEY idx_ls_scheduled   (scheduled_at),
    CONSTRAINT fk_ls_course     FOREIGN KEY (course_id)     REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_ls_instructor FOREIGN KEY (instructor_id) REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- SETTINGS (key-value store for admin settings)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS settings (
    `key`       VARCHAR(100) NOT NULL,
    `value`     LONGTEXT     NULL,
    `group`     VARCHAR(60)  NOT NULL DEFAULT 'general',
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- AUDIT LOG
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS audit_logs (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED    NULL,
    action      VARCHAR(100)    NOT NULL,
    entity_type VARCHAR(60)     NULL,
    entity_id   INT UNSIGNED    NULL,
    old_values  TEXT            NULL COMMENT 'JSON',
    new_values  TEXT            NULL COMMENT 'JSON',
    ip_address  VARCHAR(45)     NULL,
    user_agent  VARCHAR(500)    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_al_user   (user_id),
    KEY idx_al_action (action),
    KEY idx_al_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- COURSE BUNDLES
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS bundles (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    title       VARCHAR(200)    NOT NULL,
    slug        VARCHAR(220)    NOT NULL,
    description TEXT            NULL,
    price       DECIMAL(10,2)   NOT NULL,
    thumbnail   VARCHAR(500)    NULL,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bundle_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bundle_courses (
    bundle_id   INT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (bundle_id, course_id),
    CONSTRAINT fk_bc_bundle FOREIGN KEY (bundle_id) REFERENCES bundles(id) ON DELETE CASCADE,
    CONSTRAINT fk_bc_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- SUBSCRIPTIONS (optional membership plan)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS subscription_plans (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    name            VARCHAR(100)    NOT NULL,
    slug            VARCHAR(120)    NOT NULL,
    description     TEXT            NULL,
    price_monthly   DECIMAL(10,2)   NOT NULL,
    price_yearly    DECIMAL(10,2)   NULL,
    features        TEXT            NULL COMMENT 'JSON array',
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_plan_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_subscriptions (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED    NOT NULL,
    plan_id         INT UNSIGNED    NOT NULL,
    payment_id      INT UNSIGNED    NULL,
    billing_cycle   ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
    status          ENUM('active','cancelled','expired','past_due') NOT NULL DEFAULT 'active',
    started_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME        NOT NULL,
    cancelled_at    DATETIME        NULL,
    gateway_sub_id  VARCHAR(200)    NULL,
    PRIMARY KEY (id),
    KEY idx_us_user (user_id),
    CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_us_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- CART ITEMS
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS cart_items (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NOT NULL,
    course_id   INT UNSIGNED NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cart_user_course (user_id, course_id),
    CONSTRAINT fk_ci_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    CONSTRAINT fk_ci_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ────────────────────────────────────────────────────────────
-- REPORTS (user abuse / content reports)
-- ────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS reports (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_id      INT UNSIGNED NOT NULL,
    reportable_type  ENUM('course','lesson','review','user','comment') NOT NULL,
    reportable_id    INT UNSIGNED NOT NULL,
    reason           ENUM('spam','abuse','copyright','inappropriate','other') NOT NULL,
    message          TEXT         NULL,
    status           ENUM('pending','resolved','dismissed') NOT NULL DEFAULT 'pending',
    resolved_by      INT UNSIGNED NULL,
    resolved_at      DATETIME     NULL,
    admin_note       TEXT         NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_reports_status (status),
    KEY idx_reports_type   (reportable_type, reportable_id),
    CONSTRAINT fk_rep_reporter  FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_rep_resolver  FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ────────────────────────────────────────────────────────────
-- DEFAULT SETTINGS
-- ────────────────────────────────────────────────────────────
INSERT IGNORE INTO settings (`key`, `value`, `group`) VALUES
('site_name',            'EduPlatform',   'general'),
('site_tagline',         'Learn Anything, Anytime', 'general'),
('site_email',           'hello@eduplatform.com', 'general'),
('maintenance_mode',     '0',             'general'),
('registration_open',    '1',             'general'),
('instructor_auto_approve', '0',          'general'),
('platform_fee_percent', '20',            'payment'),
('default_currency',     'USD',           'payment'),
('stripe_enabled',       '1',             'payment'),
('paypal_enabled',       '1',             'payment'),
('cert_validity_years',  '2',             'certificates'),
('review_auto_approve',  '1',             'reviews'),
('max_video_size_mb',    '2048',          'uploads');