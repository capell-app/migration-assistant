<?php

declare(strict_types=1);

return [
    'reports' => 'Signierte Rollback-Berichte',
    'instructions' => 'Wiederherstellungsanweisungen',
    'signature' => 'Herkunftssignatur',
    'none_created' => 'Es wurden keine Datensätze erstellt. Prüfen Sie die Zusammenfassung der Importsitzung, bevor Sie weitere Schritte unternehmen.',
    'manual' => 'Um diesen Import manuell zurückzusetzen, prüfen Sie jedes in diesem Bericht aufgeführte erstellte Modell, entfernen Sie alle Datensätze, die nach dem Import nicht bearbeitet wurden, und löschen Sie anschließend die in der Zusammenfassung erfassten zugehörigen URLs und Medienzuweisungen.',
    'manual_heading' => 'Der Rollback kann diese Änderungen nicht rückgängig machen. Machen Sie sie nach dem Rollback einzeln manuell rückgängig:',
    'role_grant_team' => ' (Team :team)',
    'role_grant_name' => ' (:name)',
    'role_grant_privileged' => 'Zuerst prüfen: Rolle :role:name gewährt Admin-Zugriff, und ihre Zuweisung an :type #:model:team bleibt in :table, sofern der Rollback diesen Benutzer oder diese Rolle nicht entfernt. Der Rollback kann die vom Import vergebene Zuweisung nicht von einer später manuell erneut vergebenen unterscheiden. Entfernen Sie sie, sofern dieses Konto keinen Admin-Zugriff behalten soll, und führen Sie danach `php artisan permission:cache-reset` aus.',
    'role_grant_kept' => 'Rolle :role für :type #:model:team bleibt in :table, sofern der Rollback diesen Benutzer oder diese Rolle nicht entfernt: Der Rollback kann die vom Import vergebene Zuweisung nicht von einer später manuell erneut vergebenen unterscheiden. Entfernen Sie sie, wenn sie entfallen soll, und führen Sie danach `php artisan permission:cache-reset` aus.',
];
