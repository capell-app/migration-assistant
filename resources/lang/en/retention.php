<?php

declare(strict_types=1);

return [
    'description' => 'Preview import evidence retention and storage; use --prune to delete eligible evidence.',
    'report' => ':mode (:days days): :sessions sessions, :bytes archive bytes; :eligible eligible sessions, :eligible_bytes eligible bytes; :pruned pruned, :failed failed.',
    'preview' => 'Preview',
    'prune' => 'Prune',
    'eligible' => 'Eligible session: :id',
    'failed' => 'Session :id could not be processed; evidence retained. Check the application log before retrying.',
    'hold' => 'Keep these records',
    'hold_about' => 'Old import records and uploaded files can be cleared to save space. This keeps those of this import until you stop it.',
    'release' => 'Stop keeping records',
    'release_about' => 'The records and the uploaded file of this import can be cleared again once they are old.',
];
