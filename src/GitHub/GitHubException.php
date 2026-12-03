<?php

declare(strict_types=1);

namespace App\GitHub;

use RuntimeException;

/**
 * A GitHub API call failed. Messages omit response bodies, which may hold target data.
 */
final class GitHubException extends RuntimeException
{
}
