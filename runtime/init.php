<?php

// Run under the volume lock. Refuse to replace a missing key on an existing database.
$settings = '/state/app.env';
$db = '/state/database.sqlite';
if (! is_file($settings)) {
    if (file_exists($db) || file_exists('/state/service.env')) {
        throw new RuntimeException('Restore app.env from your backup before starting.');
    }
    $template = file_get_contents('.env.example');
    $config = preg_replace('/^APP_KEY=$/m', 'APP_KEY=base64:'.base64_encode(random_bytes(32)), $template);
    $config = preg_replace('/^BAILEYS_SECRET=$/m', 'BAILEYS_SECRET='.bin2hex(random_bytes(32)), $config);
    if (! file_put_contents($settings.'.tmp', $config) || ! rename($settings.'.tmp', $settings)) {
        throw new RuntimeException('Could not save the local settings.');
    }
}
if (! copy($settings, '.env') || (! is_file($db) && ! touch($db))) {
    throw new RuntimeException('Could not prepare local files.');
}
