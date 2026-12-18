<?php
/**
 * Copy this file to config.php and fill in the values.
 *
 *   cp config.sample.php config.php
 *
 * config.php is ignored by git — never commit real keys.
 */
return [
    // Firebase console -> Project settings -> General -> "Web API Key"
    // (Register a Web app first if the project has none.)
    'firebase_api_key'    => 'PASTE_YOUR_WEB_API_KEY_HERE',

    // Firebase project id (already correct for your mobile app)
    'firebase_project_id' => 'easyenglish-9eb6e',

    // Shown in the page header
    'app_name'            => 'Inventory Management',

    // Show the "Scan QR" page on the website (hidden for now)
    'show_scan'           => false,
    // Temporary "Fix Built In Hob spellings" button on Brands & categories (one-off clean-up; kept for later)
    'show_fix_spellings'  => false,

    // Show PHP errors on screen (only while developing)
    'debug'               => false,

    // Time zone used to show dates and times
    'timezone'            => 'Asia/Kolkata',

    // Upload limits
    'max_upload_mb'       => 10,
    'max_rows'            => 5000,

    // Leave as-is. Only change these for local testing against a mock server.
    'auth_base'      => 'https://identitytoolkit.googleapis.com/v1',
    'token_base'     => 'https://securetoken.googleapis.com/v1',
    'firestore_base' => 'https://firestore.googleapis.com/v1',
];
