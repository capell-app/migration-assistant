<?php

declare(strict_types=1);

use Illuminate\Support\Env;

return [
    // Optional targets are resolved only when the corresponding package is installed.
    'rollback_targets' => [
        'wordpress_redirect' => 'Capell\\UrlManager\\Models\\RedirectRule',
        'page_url' => 'Capell\\Core\\Models\\PageUrl',
        'translation' => 'Capell\\Core\\Models\\Translation',
        'permission' => 'Spatie\\Permission\\Models\\Permission',
        'role' => 'Spatie\\Permission\\Models\\Role',
        'setting' => 'Spatie\\LaravelSettings\\Models\\SettingsProperty',
        'navigation' => 'Capell\\Navigation\\Models\\Navigation',
        'article' => 'Capell\\Blog\\Models\\Article',
    ],

    'queue' => [
        'connection' => Env::get('MIGRATOR_QUEUE_CONNECTION'),
        // Without a name, imports wait in the queue that a plain `queue:work` reads.
        'name' => Env::get('MIGRATOR_QUEUE'),
    ],

    // Dedicated in-place imports re-run Artisan in a child booted from a private configuration cache.
    'dedicated_process' => [
        'entry' => null, // defaults to the application's base_path('artisan')
    ],

    'retention' => [
        'days' => 30,
    ],

    'recovery' => [
        'stale_after_minutes' => 30,
        'batch_limit' => 100,
    ],

    'disk' => Env::get('MIGRATOR_DISK', 'local'),

    'paths' => [
        'imports' => 'migration-assistant/imports',
        'exports' => 'migration-assistant/exports',
        'working' => 'migration-assistant/working',
    ],

    'limits' => [
        'max_archive_entries' => 10000,
        'max_metadata_json_bytes' => 1024 * 1024,
        'max_payload_json_bytes' => 5 * 1024 * 1024,
        'max_media_bytes' => 50 * 1024 * 1024,
        'max_package_uncompressed_bytes' => 250 * 1024 * 1024,
        // Largest package archive the import wizard accepts, in kilobytes.
        'max_package_upload_kilobytes' => 250 * 1024,
    ],

    'notifications' => [
        'enabled' => Env::get('CAPELL_MIGRATOR_NOTIFICATIONS', true),
        'channels' => ['mail', 'database'],
        'recipients' => [
            'completed' => [],
            'failed' => [],
        ],
    ],
];
