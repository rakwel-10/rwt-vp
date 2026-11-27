<?php
/*
 * Server-only settings. The live copy, env.php, is written by the GitHub
 * deploy from repository secrets (BOOK_DB_NAME, BOOK_DB_USER, BOOK_DB_PASS)
 * and is never committed. For local testing, copy this file to env.php.
 */
return [
    'db_host' => 'localhost',
    'db_name' => 'rwl_booking',
    'db_user' => 'root',
    'db_pass' => '',
    // Full address of the portal, no trailing slash.
    'base_url' => 'http://localhost:8790/booking',
    // true only on a local machine: shows errors on screen and lets
    // sign-in links appear on the page instead of being emailed.
    'dev' => true,
];
