<?php

/**
 * Regex patterns that identify ephemeral (transient) test failures.
 *
 * When a test run fails and its output matches any pattern here, PhpUnitCheckStep
 * will retry the run (up to 2 retries, 3 total attempts) before treating the
 * failure as permanent.
 *
 * Each pattern is passed to preg_match() — include delimiters and optional flags.
 *
 * @return list<non-empty-string>
 */
return [
    '/already has the same display name/i',
    '/did not complete within \d+ seconds/i',
];
