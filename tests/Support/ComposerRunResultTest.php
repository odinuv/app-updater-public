<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Support\ComposerOutcome;
use App\Support\ComposerRunResult;
use App\Support\ShellResult;
use PHPUnit\Framework\TestCase;

final class ComposerRunResultTest extends TestCase
{
    public function testListsRequirementsWithNoMatchingRelease(): void
    {
        $output = "Your requirements could not be resolved to an installable set of packages.\n\n"
            . "  Problem 1\n"
            . '    - Root composer.json requires doctrine/annotations ^3.0, found doctrine/annotations[v1.0, ..., '
            . "1.14.x-dev, 2.0.0, 2.0.1, 2.0.2, 2.0.x-dev] but it does not match the constraint.\n"
            . "  Problem 2\n"
            . '    - Root composer.json requires doctrine/doctrine-bundle ^3.0 -> satisfiable by '
            . "doctrine/doctrine-bundle[3.0.0].\n"
            . '    - doctrine/doctrine-bundle[3.0.0, ..., 3.3.4] require php ^8.4 -> your php version (8.2.35) '
            . "does not satisfy that requirement.\n";

        $result = new ComposerRunResult(ComposerOutcome::Conflict, new ShellResult(2, $output));

        self::assertSame(['doctrine/annotations'], $result->requirementsWithNoMatchingRelease());
    }
}
