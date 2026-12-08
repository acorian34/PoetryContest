<?php
// ---- EDIT THESE BEFORE GOING LIVE ----
const CONTEST_NAME    = 'New Braunfels Writers Guild Contests';   // site title; the individual contests are created on the admin Contests page
const SETUP_KEY       = 'change-me-setup';   // only used once, on setup.php, to create the first administrator account
// Judges and administrators are database users with their own logins: create the first admin on setup.php, then add judges and admins in the app.
const DEFAULT_MAX_ENTRIES = 2;                // pre-filled when creating a contest; each contest has its own limit
const SCORE_MAX       = 10;                  // judges score each entry from 1 to this number
const MAX_FILE_BYTES  = 5 * 1024 * 1024;     // 5 MB

// MySQL connection
const DB_HOST = 'localhost';
const DB_PORT = 3306;
const DB_NAME = 'poetry_contest';
const DB_USER = 'poetry_user';
const DB_PASS = 'change-me-db';


const ALLOWED_EXT = ['pdf', 'doc', 'docx', 'odt'];   // odt = OpenDocument (LibreOffice / OpenOffice)

// Uploaded poems are stored in DATA_DIR/files (blocked from the web by data/.htaccess).
// For best security, move this folder OUTSIDE your web root and change the path here.
const DATA_DIR = __DIR__ . '/data';

// ---- EMAIL (SMTP) ----
// Fill these in so registration notices can be sent. Leave MAIL_ENABLED false (or MAIL_HOST empty) to send nothing.
const MAIL_ENABLED    = false;                         // set to true once the settings below are filled in
const MAIL_HOST       = 'smtp.example.com';            // your SMTP server, e.g. mail.yourdomain.org
const MAIL_PORT       = 587;                           // 587 for STARTTLS, 465 for SSL
const MAIL_ENCRYPTION = 'tls';                         // 'tls' (STARTTLS, port 587), 'ssl' (port 465) or '' for none
const MAIL_USERNAME   = 'CHANGE_ME_SMTP_USERNAME';     // SMTP login, often the full email address
const MAIL_PASSWORD   = 'CHANGE_ME_SMTP_PASSWORD';     // SMTP password or app password
const MAIL_FROM       = 'contests@example.com';        // From address (should be an address on your domain)
const MAIL_FROM_NAME  = 'New Braunfels Writers Guild Contests';  // From name

// ---- PASSWORD RESET ----
// Public address of this site's folder, used to build the link in password reset emails (no trailing slash), e.g. 'https://www.yourdomain.org/contest'.
// Leave empty to work it out from the request (fine on most servers, but setting it is safer).
const APP_BASE_URL = '';
const RESET_TOKEN_MINUTES = 60;                        // how long a reset link stays valid
