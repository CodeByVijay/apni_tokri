<?php

declare(strict_types=1);

/** Cleanup could not tie order quantities to specific cart rows; customer cart must not be mutated. */
final class CartCleanupAmbiguousException extends RuntimeException
{
}