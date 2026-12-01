<?php

namespace Tests\Support;

use Exception;

/**
 * Thrown on purpose by tests to force a rollback. It does not extend RuntimeException, so catching it never
 * swallows PHPUnit's own assertion failures (which do).
 */
class SimulatedFailure extends Exception {}
