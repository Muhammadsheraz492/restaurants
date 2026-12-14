<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A quantity typed in a unit that cannot become the item's own — millilitres
 * of something weighed in grams. That is the user's input to fix, not a fault
 * in the system, so it answers 422 with the reason (see bootstrap/app.php)
 * and, being a RuntimeException, is caught by every controller that already
 * turns a service's refusal into a 422.
 */
class UnitConversionException extends RuntimeException
{
}
