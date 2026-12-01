<?php

declare(strict_types=1);

return [
    'reports' => 'Signed rollback reports',
    'instructions' => 'Recovery instructions',
    'signature' => 'Provenance signature',
    'none_created' => 'No records were created. Review the import session summary before taking further action.',
    'manual' => 'To roll back this import manually, review each created model listed in this report, remove any records that were not edited after import, then clear related URLs and media assignments recorded in the summary.',
    'manual_heading' => 'Rollback cannot undo these changes. After running the rollback, undo each one by hand:',
    'role_grant_team' => ' (team :team)',
    'role_grant_name' => ' (:name)',
    'role_grant_privileged' => 'Review this first: role :role:name gives admin access, and its grant to :type #:model:team stays in :table unless the rollback removes that user or role. The rollback cannot tell the grant the import made from one made again by hand. Remove it unless this account should keep admin access, then run `php artisan permission:cache-reset`.',
    'role_grant_kept' => 'Role :role on :type #:model:team stays in :table unless the rollback removes that user or role: the rollback cannot tell the grant the import made from one made again by hand. Remove it if it should go, then run `php artisan permission:cache-reset`.',
];
