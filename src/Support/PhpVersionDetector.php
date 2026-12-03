<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Detects a target repo's PHP major.minor. The Dockerfile is authoritative (it is
 * what actually runs); composer.json's require.php floor is the fallback for repos
 * without one (libraries). Returning null lets the caller surface "unknown" instead
 * of silently aiming upgrade steps at their newest default targets.
 */
final class PhpVersionDetector
{
    public function detect(string $repoPath): ?string
    {
        $dockerfilePath = $repoPath . '/Dockerfile';
        if (file_exists($dockerfilePath)) {
            $version = $this->fromDockerfileContent((string) file_get_contents($dockerfilePath));
            if ($version !== null) {
                return $version;
            }
        }

        $composerPath = $repoPath . '/composer.json';
        if (file_exists($composerPath)) {
            return $this->fromComposerJsonContent((string) file_get_contents($composerPath));
        }

        return null;
    }

    public function fromDockerfileContent(string $content): ?string
    {
        if (preg_match('/^FROM\s+\S*php\S*:(\d+\.\d+)/mi', $content, $matches)) {
            return $matches[1];
        }

        if (preg_match('/^FROM\s+\S+php(\d)(\d+)\b/mi', $content, $matches)) {
            return $matches[1] . '.' . $matches[2];
        }

        return null;
    }

    public function fromComposerJsonContent(string $json): ?string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        $require = $data['require'] ?? [];
        $constraint = is_array($require) ? ($require['php'] ?? null) : null;
        if (!is_string($constraint)) {
            return null;
        }
        // The first X.Y is the floor for every form we write or expect (^8.2, >=8.1, ~8.2.0,
        // 8.3.*); a compound constraint takes its first alternative.
        if (preg_match('/(\d+)\.(\d+)/', $constraint, $m)) {
            return $m[1] . '.' . $m[2];
        }
        return null;
    }
}
