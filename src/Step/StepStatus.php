<?php

declare(strict_types=1);

namespace App\Step;

enum StepStatus
{
    case Success;
    case NothingToDo;
    case PrerequisiteFailed;
    case BuildFailed;
}
