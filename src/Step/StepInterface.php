<?php

declare(strict_types=1);

namespace App\Step;

interface StepInterface
{
    public function run(StepContext $context): StepResult;
}
