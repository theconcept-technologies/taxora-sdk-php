<?php

declare(strict_types=1);

namespace Taxora\Sdk\Enums;

/**
 * Outcome of VatEndpoint::registerFacts() — what the official commercial register lookup gave.
 */
enum RegisterFactsStatus: string
{
    /** The register has something to tell: see VatRegisterFacts::$note and $announcements. */
    case FOUND = 'found';

    /** The register was asked and has nothing relevant on this company. */
    case EMPTY = 'empty';

    /** The register could not be reached; retry with refresh: true (VatRegisterFacts::$canRetry). */
    case ERROR = 'error';

    /** Nothing cached yet and fetch was not requested — call again with fetch: true. */
    case NOT_CHECKED = 'not_checked';

    /** No register source for this country (or the sandbox). */
    case UNAVAILABLE = 'unavailable';

    /** A status this SDK version does not know yet. */
    case UNKNOWN = 'unknown';

    /** Tolerant mapping: unrecognized values become UNKNOWN instead of throwing. */
    public static function fromValue(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (!is_scalar($value)) {
            return self::UNKNOWN;
        }

        return self::tryFrom(strtolower(trim((string) $value))) ?? self::UNKNOWN;
    }
}
