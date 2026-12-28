<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Exceptions;

use RuntimeException;

/** The bytes are not of a kind Capell stores from a file somebody else made. */
final class UnsupportedImportedMediaException extends RuntimeException {}
