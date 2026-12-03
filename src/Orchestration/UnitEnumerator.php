<?php

declare(strict_types=1);

namespace App\Orchestration;

use App\GitHub\GhRepo;

/**
 * Derives upgrade units from a tree listing: the root `composer.json`, else each
 * `libs/<name>/composer.json`.
 */
final class UnitEnumerator
{
    /**
     * @param list<string> $treePaths
     * @return list<UpgradeUnit>
     */
    public static function fromTree(GhRepo $repo, array $treePaths): array
    {
        if (in_array('composer.json', $treePaths, true)) {
            return [new UpgradeUnit(
                $repo->fullName,
                $repo->name,
                $repo->cloneUrl,
                $repo->defaultBranch,
                '',
                $repo->name,
            )];
        }

        $units = [];
        foreach ($treePaths as $path) {
            if (preg_match('#^libs/([^/]+)/composer\.json$#', $path, $m) !== 1) {
                continue;
            }
            $slug         = $repo->name . '-' . $m[1];
            $units[$slug] = new UpgradeUnit(
                $repo->fullName,
                $repo->name,
                $repo->cloneUrl,
                $repo->defaultBranch,
                'libs/' . $m[1],
                $slug,
            );
        }
        ksort($units, SORT_STRING);

        return array_values($units);
    }
}
