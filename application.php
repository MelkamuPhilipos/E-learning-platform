<?php

// ─── Application ─────────────────────────────────────────────────────────────
define('APP_NAME',      'EduPlatform');
define('APP_VERSION',   '1.0.0');
define('APP_ENV',       getenv('APP_ENV') ?: 'production');   // development | production
define('APP_DEBUG',     APP_ENV === 'development');
define('APP_URL',       getenv('APP_URL') ?: 'https://yourdomain.com');
define('APP_TIMEZONE',  'UTC');
date_default_timezone_set(APP_TIMEZONE);

// ─── Paths ────────────────────────────────────────────────────────────────────
define('ROOT_PATH',    dirname(__DIR__));
define('UPLOAD_PATH',  ROOT_PATH . '/uploads');
define('LOG_PATH',     ROOT_PATH . '/logs');
define('CACHE_PATH',   ROOT_PATH . '/cache');

// ─── Upload Limits ───────────────────────────────────────────────────────────
define('MAX_VIDEO_SIZE',    2 * 1024 * 1024 * 1024);   // 2 GB
define('MAX_DOC_SIZE',      50  * 1024 * 1024);         // 50 MB
define('MAX_IMAGE_SIZE',    5   * 1024 * 1024);         // 5 MB
define('ALLOWED_VIDEO_TYPES',  ['video/mp4', 'video/webm', 'video/ogg']);
define('ALLOWED_DOC_TYPES',    ['application/pdf', 'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
define('ALLOWED_IMAGE_TYPES',  ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);

// ─── Security ────────────────────────────────────────────────────────────────
define('JWT_SECRET',        getenv('JWT_SECRET')        ?: 'CHANGE_THIS_SECRET_KEY_IN_PRODUCTION');
define('JWT_EXPIRY',        60 * 60 * 24);          // 24 hours in seconds
define('REFRESH_EXPIRY',    60 * 60 * 24 * 30);     // 30 days
define('BCRYPT_COST',       12);
define('CSRF_TOKEN_LENGTH', 32);
define('SESSION_LIFETIME',  60 * 60 * 24);          // 24 hours
define('MAX_LOGIN_ATTEMPTS',5);
define('LOCKOUT_DURATION',  15 * 60);               // 15 minutes

// ─── Pagination ───────────────────────────────────────────────────────────────
define('DEFAULT_PAGE_SIZE', 20);
define('MAX_PAGE_SIZE',     100);

// ─── Payment Gateways ────────────────────────────────────────────────────────
define('STRIPE_SECRET_KEY',      getenv('STRIPE_SECRET_KEY')      ?: '');
define('STRIPE_PUBLISHABLE_KEY', getenv('STRIPE_PUBLISHABLE_KEY') ?: '');
define('STRIPE_WEBHOOK_SECRET',  getenv('STRIPE_WEBHOOK_SECRET')  ?: '');
define('PAYPAL_CLIENT_ID',       getenv('PAYPAL_CLIENT_ID')       ?: '');
define('PAYPAL_SECRET',          getenv('PAYPAL_SECRET')          ?: '');
define('PAYPAL_MODE',            getenv('PAYPAL_MODE')            ?: 'sandbox');   // sandbox | live
define('PLATFORM_FEE_PERCENT',   20);   // Platform takes 20% of each sale

// ─── Email ────────────────────────────────────────────────────────────────────
define('MAIL_HOST',      getenv('MAIL_HOST')     ?: 'smtp.mailtrap.io');
define('MAIL_PORT',      getenv('MAIL_PORT')     ?: 587);
define('MAIL_USERNAME',  getenv('MAIL_USERNAME') ?: '');
define('MAIL_PASSWORD',  getenv('MAIL_PASSWORD') ?: '');
define('MAIL_FROM',      getenv('MAIL_FROM')     ?: 'noreply@yourdomain.com');
define('MAIL_FROM_NAME', APP_NAME);
define('MAIL_ENCRYPTION','tls');

// ─── Cache ────────────────────────────────────────────────────────────────────
define('CACHE_TTL_SHORT',  5 * 60);          // 5 minutes
define('CACHE_TTL_MEDIUM', 60 * 60);         // 1 hour
define('CACHE_TTL_LONG',   24 * 60 * 60);    // 24 hours

// ─── CDN / Storage ───────────────────────────────────────────────────────────
define('CDN_URL',           getenv('CDN_URL') ?: '');
define('STORAGE_DRIVER',    getenv('STORAGE_DRIVER') ?: 'local');   // local | s3
define('AWS_BUCKET',        getenv('AWS_BUCKET') ?: '');
define('AWS_REGION',        getenv('AWS_REGION') ?: 'us-east-1');
define('AWS_ACCESS_KEY',    getenv('AWS_ACCESS_KEY') ?: '');
define('AWS_SECRET_KEY',    getenv('AWS_SECRET_KEY_ENV') ?: '');

// ─── Certificate ─────────────────────────────────────────────────────────────
define('CERT_TEMPLATE_PATH', ROOT_PATH . '/uploads/certificates/');
define('CERT_FONT_PATH',     ROOT_PATH . '/utils/fonts/');
define('CERT_VALIDITY_YEARS', 2);

// ─── Roles ───────────────────────────────────────────────────────────────────
define('ROLE_ADMIN',      'admin');
define('ROLE_INSTRUCTOR', 'instructor');
define('ROLE_STUDENT',    'student');

// ─── Course Status ───────────────────────────────────────────────────────────
define('COURSE_DRAFT',     'draft');
define('COURSE_PENDING',   'pending_review');
define('COURSE_PUBLISHED',  'published');
define('COURSE_ARCHIVED',   'archived');

// ─── Enrollment Status ───────────────────────────────────────────────────────
define('ENROLL_ACTIVE',    'active');
define('ENROLL_COMPLETED', 'completed');
define('ENROLL_CANCELLED', 'cancelled');

// ─── Payment Status ──────────────────────────────────────────────────────────
define('PAYMENT_PENDING',   'pending');
define('PAYMENT_COMPLETED', 'completed');
define('PAYMENT_FAILED',    'failed');
define('PAYMENT_REFUNDED',  'refunded');