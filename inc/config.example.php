<?php
// Copy to ../private/gemeinsamegeschichte.php relative to the webroot, never commit real credentials.
return [
    'STORY_DB_HOST' => 'localhost',
    'STORY_DB_PORT' => '3306',
    'STORY_DB_NAME' => 'DATENBANKNAME',
    'STORY_DB_USER' => 'DATENBANKBENUTZER',
    'STORY_DB_PASSWORD' => 'DATENBANKPASSWORT',
    // Optional distinct password for installation-wide integration management.
    'STORY_SETUP_PASSWORD' => '',
    'STORY_PIXABAY_KEY' => '',
    'STORY_ELEVENLABS_KEY' => '',
    'STORY_ELEVENLABS_VOICE' => 'JBFqnCBsd6RMkjVDRZzb',
    'STORY_ELEVENLABS_MODEL' => 'eleven_multilingual_v2',
    // Optional absolute HTTPS base URL (including subdirectory, if applicable).
    'STORY_PUBLIC_URL' => '',
    // Public legal information: alternatively enter through protected setup.
    'STORY_LEGAL_NAME' => '',
    'STORY_LEGAL_ADDRESS' => '',
    'STORY_LEGAL_EMAIL' => '',
    'STORY_LEGAL_PHONE' => '',
    'STORY_LEGAL_EXTRA' => '',
    'STORY_LEGAL_HOST' => '',
    'STORY_LEGAL_RETENTION' => '',
    'STORY_LEGAL_TRANSFERS' => '',
    'STORY_LEGAL_AUTHORITY' => '',
    'STORY_LEGAL_DPO' => '',
];
