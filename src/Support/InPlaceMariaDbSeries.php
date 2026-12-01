<?php

declare(strict_types=1);

namespace Capell\MigrationAssistant\Support;

use Capell\MigrationAssistant\Enums\InPlaceDatabaseRefusalReason;

/**
 * The MariaDB release series whose metadata semantics the in-place privilege, trigger and foreign-key proof has been
 * verified against. A series is added only after the in-place MariaDB suite passes on it; every other server is refused.
 */
final class InPlaceMariaDbSeries
{
    /** @var list<string> */
    public const array SUPPORTED = ['10.11', '11.8'];

    /** Returns the supported series a MariaDB VERSION() string belongs to, or null for any other server. */
    public static function fromVersion(mixed $version): ?string
    {
        if (! is_string($version)) {
            return null;
        }

        $series = implode('|', array_map(static fn (string $series): string => preg_quote($series, '/'), self::SUPPORTED));

        return preg_match('/\A(' . $series . ')\.[0-9]+-MariaDB(?:-|\z)/D', $version, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * Returns the one series every profile reported. Profiles that disagree are refused, so a plan always records a
     * single proven series.
     *
     * @param  list<string|null>  $series
     */
    public static function agreed(array $series): string
    {
        $agreed = array_values(array_unique($series));
        if (count($agreed) !== 1) {
            throw InPlaceDatabaseRefusalReason::ProfileMismatch->exception('The restricted profiles report different MariaDB release series.');
        }

        if ($agreed[0] === null) {
            throw InPlaceDatabaseRefusalReason::Unsupported->exception('In-place imports currently require MariaDB ' . self::label() . '.');
        }

        return $agreed[0];
    }

    public static function label(): string
    {
        return implode(' or ', self::SUPPORTED);
    }
}
