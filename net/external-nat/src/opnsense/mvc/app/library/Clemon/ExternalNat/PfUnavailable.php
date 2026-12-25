<?php
namespace Clemon\ExternalNat;

/** Only a positive disabled status qualifies for an early retry on recovery. */
final class PfUnavailable extends \RuntimeException
{
}
