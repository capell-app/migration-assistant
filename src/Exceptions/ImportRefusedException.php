<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use Capell\MigrationAssistant\Contracts\SafeFailureMessage;
use LogicException;

/** A refusal with fixed, translated text, safe to show in a failure description. */
final class ImportRefusedException extends LogicException implements SafeFailureMessage, TellsPeopleWhy
{
    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
