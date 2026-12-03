<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * Identifiers of a private target repo that must never appear in a public feedback change. Short
 * and generic words are dropped so ordinary prose passes.
 */
final class ForbiddenTerms
{
    private const int MIN_LENGTH = 4;

    /** Compared lowercase. */
    private const array STOPLIST = [
        'libs', 'lib', 'src', 'test', 'tests', 'keboola', 'vendor', 'main', 'master', 'php', 'app',
        'apps', 'composer', 'config', 'docs', 'bin', 'index', 'readme', 'client', 'bundle', 'service', 'services',
        'base', 'abstract', 'interface', 'exception', 'helper', 'utils', 'model', 'entity', 'kernel',
        'command', 'controller', 'factory', 'types', 'type', 'data', 'core', 'common',
        // Basenames nearly every PHP repo has.
        'component', 'configdefinition', 'datadirtest', 'bootstrap', 'application', 'appkernel',
        'functionaltest', 'testcase', 'abstracttestcase', 'extension', 'configuration', 'compilerpass',
        'subscriber', 'listener', 'handler', 'repository', 'migration', 'fixtures',
    ];

    /**
     * @param list<string> $psr4Namespaces
     * @param list<string> $changedFiles
     * @return list<string> deduped (case-insensitively, first spelling wins), filtered terms
     */
    public static function build(
        string $repoName,
        string $slug,
        string $unitPath,
        array $psr4Namespaces,
        array $changedFiles,
    ): array {
        $candidates = [$repoName, $slug];
        foreach (explode('/', $unitPath) as $segment) {
            $candidates[] = $segment;
        }
        foreach ($psr4Namespaces as $namespace) {
            $trimmed = trim($namespace, '\\');
            $candidates[] = $trimmed;
            foreach (explode('\\', $trimmed) as $segment) {
                $candidates[] = $segment;
            }
        }
        foreach ($changedFiles as $file) {
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
                $candidates[] = pathinfo($file, PATHINFO_FILENAME);
            }
        }

        $terms = [];
        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            $key = strtolower($candidate);
            if (strlen($candidate) < self::MIN_LENGTH || in_array($key, self::STOPLIST, true)) {
                continue;
            }
            $terms[$key] ??= $candidate;
        }

        return array_values($terms);
    }

    /**
     * @return list<string> PSR-4 namespaces and their segments
     */
    public static function namespacesFromComposerJson(string $composerJson): array
    {
        $data = json_decode($composerJson, true);
        if (!is_array($data)) {
            return [];
        }

        $namespaces = [];
        foreach (['autoload', 'autoload-dev'] as $section) {
            $block = $data[$section] ?? null;
            $psr4 = is_array($block) ? ($block['psr-4'] ?? null) : null;
            if (!is_array($psr4)) {
                continue;
            }
            foreach (array_keys($psr4) as $namespace) {
                $trimmed = trim((string) $namespace, '\\');
                if ($trimmed === '') {
                    continue;
                }
                $namespaces[$trimmed] = true;
                foreach (explode('\\', $trimmed) as $segment) {
                    $namespaces[$segment] = true;
                }
            }
        }

        return array_map('strval', array_keys($namespaces));
    }
}
