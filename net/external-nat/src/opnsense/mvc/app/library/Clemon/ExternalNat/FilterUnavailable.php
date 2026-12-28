<?php
namespace Clemon\ExternalNat;

/** Never treat failure to coordinate with the system ruleset as proof of an idle filter. */
class FilterUnavailable extends \RuntimeException
{
}
