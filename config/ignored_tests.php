<?php

/**
 * Tests whose failure never fails a build or test gate: known-flaky tests in a target repo
 * that retrying doesn't reliably fix.
 *
 * When a run through EphemeralBuildRetry fails and EVERY failed test is listed here, the run
 * counts as passed and the tests are reported under "Ignored Tests" in summary.log. A single
 * unlisted failure keeps the run failed.
 *
 * Caveat: the tests still fail, so in a composer chain like `composer ci` any script AFTER
 * phpunit is skipped. Only list tests of repos whose chain ends with phpunit.
 *
 * Entries are `Fully\Qualified\TestClass::testMethod`, as PHPUnit prints them in its
 * failure list (data-set suffixes stripped).
 *
 * @return list<non-empty-string>
 */
return [
    // keboola/flugkräuter-service: sleep(5), then expect the event to be listed; event indexing
    // regularly lags past that and the test sees zero events.
    'App\Tests\Controller\Variables\CreateActionFunctionalTest::testCreateVariable',
    'App\Tests\Controller\Variables\DeleteActionFunctionalTest::testDeleteVariable',
    // keboola/drachenfunke-service  : compares the response with the entity's toApiResponse() built after
    // the request; a Unix-seconds timestamp in it is off by one when a second boundary falls
    // between the two.
    'App\Tests\Controller\Marketplaces\ResolveActionFunctionalTest::testHandling',
];
