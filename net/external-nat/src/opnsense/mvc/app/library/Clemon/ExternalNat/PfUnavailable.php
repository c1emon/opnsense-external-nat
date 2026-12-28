<?php
namespace Clemon\ExternalNat;

/** An outage by itself does not make a committed opening safe to retry. */
final class PfUnavailable extends \RuntimeException
{
    public const VERIFIED_DETACHMENT = 1;
}
