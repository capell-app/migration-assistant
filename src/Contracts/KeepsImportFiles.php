<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Contracts;

use Capell\MigrationAssistant\Models\ImportSession;
use RuntimeException;

/** An importer that keeps files of its own while an import may still be tried again, and can take them away. */
interface KeepsImportFiles
{
    /** The size of what is still there, in bytes. */
    public function sizeOfFiles(ImportSession $session): int;

    /** @throws RuntimeException when the files are not where this importer puts them, or could not be removed */
    public function removeFiles(ImportSession $session): void;
}
