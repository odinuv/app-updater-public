<?php

declare(strict_types=1);

namespace App\Support;

final readonly class ComposerRunResult
{
    public function __construct(
        public ComposerOutcome $outcome,
        public ShellResult $shell,
    ) {
    }

    public function successful(): bool
    {
        return $this->outcome === ComposerOutcome::Success;
    }

    /**
     * Root requirements composer found no version at all for: the package exists, but no release
     * matches the constraint (doctrine/annotations at `^3.0`, abandoned at 2.0.2). A version that
     * exists but conflicts is reported differently, so it isn't listed here.
     *
     * @return list<string>
     */
    public function requirementsWithNoMatchingRelease(): array
    {
        preg_match_all(
            '#Root composer\.json requires (\S+) [^\n]*?, found \1\[[^\n]*\] but it does not match the constraint#',
            $this->shell->output,
            $m,
        );
        return array_values(array_unique($m[1]));
    }
}
