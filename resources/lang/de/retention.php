<?php

declare(strict_types=1);

return [
    'description' => 'Vorschau der Aufbewahrung und Speicherung von Importnachweisen; mit --prune werden berechtigte Nachweise gelöscht.',
    'report' => ':mode (:days Tage): :sessions Sitzungen, :bytes Byte Archivgröße; :eligible berechtigte Sitzungen, :eligible_bytes berechtigte Byte; :pruned bereinigt, :failed fehlgeschlagen.',
    'preview' => 'Vorschau',
    'prune' => 'Bereinigen',
    'eligible' => 'Berechtigte Sitzung: :id',
    'failed' => 'Sitzung :id konnte nicht verarbeitet werden; die Nachweise wurden beibehalten. Prüfen Sie das Anwendungsprotokoll, bevor Sie es erneut versuchen.',
    'hold' => 'Protokolle aufbewahren',
    'hold_about' => 'Alte Importprotokolle und hochgeladene Dateien können gelöscht werden, um Platz zu sparen. Die dieses Imports bleiben erhalten, bis Sie das beenden.',
    'release' => 'Nicht mehr aufbewahren',
    'release_about' => 'Protokolle und Datei dieses Imports können wieder gelöscht werden, sobald sie alt sind.',
];
