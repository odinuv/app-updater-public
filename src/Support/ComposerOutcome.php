<?php

declare(strict_types=1);

namespace App\Support;

enum ComposerOutcome
{
    /** Exit code 0. */
    case Success;
    /** Dependency resolution conflict — fallback chains may try a lower target. */
    case Conflict;
    /** Packages installed and lock file written, but a post-update script (cache:clear, …) failed. */
    case PostScriptFailure;
    /** Any other failure (invalid composer.json, network, …) — treat as fatal. */
    case Failure;
}
