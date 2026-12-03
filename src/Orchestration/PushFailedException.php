<?php

declare(strict_types=1);

namespace App\Orchestration;

use RuntimeException;

/**
 * `git push` failed. The message holds only the exit code, so it is safe to log publicly.
 */
final class PushFailedException extends RuntimeException
{
}
