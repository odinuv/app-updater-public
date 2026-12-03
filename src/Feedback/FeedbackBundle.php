<?php

declare(strict_types=1);

namespace App\Feedback;

use App\GitHub\GhComment;
use App\GitHub\GhPull;
use App\Orchestration\PrMetadata;
use RuntimeException;

/**
 * The on-disk input of one feedback session under `<dir>/<id>/`, written by the collector and read
 * back by the output checks.
 */
final class FeedbackBundle
{
    private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * @param list<string> $forbiddenTerms
     * @param array<int, string> $commentUrls
     * @param list<array{label: string, text: string}> $verbatimSources
     */
    private function __construct(
        private readonly string $pullUrl,
        private readonly string $pullState,
        private readonly string $repo,
        private readonly int $number,
        private readonly array $forbiddenTerms,
        private readonly array $commentUrls,
        private readonly array $verbatimSources,
    ) {
    }

    /** @return string */
    public static function id(GhPull $pull): string
    {
        return str_replace('/', '-', $pull->repo) . '-' . $pull->number;
    }

    /**
     * @param list<GhComment> $humanComments
     * @param list<string> $forbiddenTerms
     * @return string the bundle directory
     */
    public static function write(
        string $dir,
        GhPull $pull,
        array $humanComments,
        string $diff,
        ?PrMetadata $meta,
        array $forbiddenTerms,
    ): string {
        $bundleDir = rtrim($dir, '/\\') . '/' . self::id($pull);
        if (!is_dir($bundleDir) && !mkdir($bundleDir, 0o777, true) && !is_dir($bundleDir)) {
            throw new RuntimeException('Cannot create the feedback bundle directory.');
        }

        $comments = array_map(static fn (GhComment $c): array => [
            'id'         => $c->id,
            'kind'       => $c->kind,
            'author'     => $c->authorLogin,
            'html_url'   => $c->htmlUrl,
            'body'       => $c->body,
            'path'       => $c->path,
            'line'       => $c->line,
            'diff_hunk'  => $c->diffHunk,
        ], $humanComments);

        self::put($bundleDir . '/comments.json', self::json($comments));
        self::put($bundleDir . '/diff.patch', $diff);
        self::put($bundleDir . '/meta.json', self::json([
            'repo'     => $pull->repo,
            'number'   => $pull->number,
            'state'    => $pull->merged ? 'merged' : ($pull->state === 'closed' ? 'closed' : 'open'),
            'title'    => $pull->title,
            'html_url' => $pull->htmlUrl,
            'metadata' => $meta === null ? null : [
                'updater_sha' => $meta->updaterSha,
                'run_url'     => $meta->runUrl,
                'slug'        => $meta->slug,
                'unit_path'   => $meta->unitPath,
                'outcome'     => $meta->outcome,
            ],
        ]));
        self::put($bundleDir . '/forbidden-terms.json', self::json($forbiddenTerms));

        return $bundleDir;
    }

    public static function read(string $bundleDir): self
    {
        $meta     = self::load($bundleDir . '/meta.json');
        $comments = self::load($bundleDir . '/comments.json');
        $terms    = self::load($bundleDir . '/forbidden-terms.json');

        $urls = [];
        $sources = [];
        foreach ($comments as $comment) {
            if (!is_array($comment) || !is_int($comment['id'] ?? null)) {
                continue;
            }
            if (is_string($comment['html_url'] ?? null)) {
                $urls[$comment['id']] = $comment['html_url'];
            }
            $label = 'comment ' . $comment['id'];
            if (is_string($comment['body'] ?? null)) {
                $sources[] = ['label' => $label, 'text' => $comment['body']];
            }
            if (is_string($comment['diff_hunk'] ?? null)) {
                $sources[] = ['label' => $label, 'text' => VerbatimOverlap::hunkText($comment['diff_hunk'])];
            }
        }
        $diffPath = $bundleDir . '/diff.patch';
        $diff = is_file($diffPath) ? file_get_contents($diffPath) : false;
        if (!is_string($diff)) {
            throw new RuntimeException('Feedback bundle file is missing: diff.patch');
        }
        foreach (VerbatimOverlap::addedBlocks($diff) as $block) {
            $sources[] = ['label' => 'target diff', 'text' => $block];
        }

        if (!is_string($meta['html_url'] ?? null) || !is_string($meta['state'] ?? null)
            || !is_string($meta['repo'] ?? null) || !is_int($meta['number'] ?? null)
        ) {
            throw new RuntimeException('Feedback bundle meta.json is malformed.');
        }

        return new self(
            $meta['html_url'],
            $meta['state'],
            $meta['repo'],
            $meta['number'],
            array_values(array_filter($terms, 'is_string')),
            $urls,
            $sources,
        );
    }

    /**
     * @return list<array{label: string, text: string}> private text the session must not copy
     */
    public function verbatimSources(): array
    {
        return $this->verbatimSources;
    }

    public function pullUrl(): string
    {
        return $this->pullUrl;
    }

    /** @return string "merged" | "closed" | "open" */
    public function pullState(): string
    {
        return $this->pullState;
    }

    public function repo(): string
    {
        return $this->repo;
    }

    public function number(): int
    {
        return $this->number;
    }

    /** @return list<string> */
    public function forbiddenTerms(): array
    {
        return $this->forbiddenTerms;
    }

    /** @return array<int, string> comment id => html_url */
    public function commentUrls(): array
    {
        return $this->commentUrls;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, self::JSON_FLAGS) . "\n";
    }

    private static function put(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write a feedback bundle file.');
        }
    }

    /** @return array<mixed> */
    private static function load(string $path): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            throw new RuntimeException('Feedback bundle file is missing or not valid JSON: ' . basename($path));
        }

        return $data;
    }
}
