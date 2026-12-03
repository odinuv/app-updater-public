<?php

declare(strict_types=1);

namespace App\Tests\Pipeline;

use App\Pipeline\StepRegistry;
use PHPUnit\Framework\TestCase;

final class StepRegistryTest extends TestCase
{
    public function testCheckBlockChildBelongsToTheLongestParent(): void
    {
        self::assertSame('roadrunner', StepRegistry::checkBlockParentOf('roadrunner-tests'));
        self::assertSame('roadrunner-v3', StepRegistry::checkBlockParentOf('roadrunner-v3-tests'));
        self::assertSame('php-upgrade', StepRegistry::checkBlockParentOf('php-upgrade-rector-fix'));
    }

    public function testAParentIsNeverAChildOfAnotherBlock(): void
    {
        self::assertNull(StepRegistry::checkBlockParentOf('roadrunner-v3'));
        self::assertNull(StepRegistry::checkBlockParentOf('final-tests'));
    }
}
