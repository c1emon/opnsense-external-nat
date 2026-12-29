<?php

namespace Clemon\ExternalNat;

/** Stable web reason with a separate, actionable message for the local console. */
final class PolicyConflict extends \DomainException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
