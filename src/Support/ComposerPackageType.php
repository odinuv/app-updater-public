<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Library vs application from composer.json's `type`. A missing `type` is a library, as in Composer
 * itself; anything other than library / symfony-bundle / project is rejected.
 */
final class ComposerPackageType
{
    /**
     * @param array<mixed> $composer decoded composer.json
     * @throws RuntimeException when the type is present but unsupported
     */
    public static function isLibrary(array $composer): bool
    {
        $type = $composer['type'] ?? 'library';

        return match ($type) {
            'library', 'symfony-bundle' => true,
            'project' => false,
            default => throw new RuntimeException(sprintf(
                'Unsupported composer.json "type": %s. Expected "library" or "symfony-bundle" (treated as a '
                . 'library) or "project" (treated as an application).',
                is_string($type) && $type !== '' ? '"' . $type . '"' : '(empty)',
            )),
        };
    }
}
