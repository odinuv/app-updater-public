<?php

declare(strict_types=1);

namespace App\Orchestration;

/**
 * The unit to upgrade, the branch to build on and the branch to push.
 */
final readonly class Selection
{
    public function __construct(
        public UpgradeUnit $unit,
        public string $baseBranch,
        public ?int $parentPr,
        public string $branch,
    ) {
    }

    /**
     * @return array{
     *     repo: string,
     *     cloneUrl: string,
     *     defaultBranch: string,
     *     unitPath: string,
     *     slug: string,
     *     baseBranch: string,
     *     parentPr: ?int,
     *     branch: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'repo'          => $this->unit->repo,
            'cloneUrl'      => $this->unit->cloneUrl,
            'defaultBranch' => $this->unit->defaultBranch,
            'unitPath'      => $this->unit->unitPath,
            'slug'          => $this->unit->slug,
            'baseBranch'    => $this->baseBranch,
            'parentPr'      => $this->parentPr,
            'branch'        => $this->branch,
        ];
    }
}
