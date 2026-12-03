<?php

declare(strict_types=1);

namespace App\Feedback;

/**
 * Renders the PR carrying a feedback change: it links the source PR and comments, never quotes
 * them, and neutralises `<!--` so session text cannot hide an HTML comment.
 */
final class FeedbackPrBodyBuilder
{
    private const int TITLE_MAX = 72;
    public const string CI_NOTE = "The session's composer ci result is not trusted — run `composer ci` locally "
        . '(or in your own CI) before merging.';

    public static function title(SessionResult $result): string
    {
        $title = trim(self::neutralise(mb_substr(trim($result->title), 0, self::TITLE_MAX)));

        return 'fix(feedback): ' . ($title === '' ? 'apply review feedback' : $title);
    }

    public static function build(
        FeedbackBundle $bundle,
        SessionResult $result,
        bool $touchesStepLogic,
        bool $touchesCiConfig = false,
    ): string {
        $urls = $bundle->commentUrls();
        $body = sprintf("Source: %s (%s)\n", $bundle->pullUrl(), $bundle->pullState());

        if ($result->rules !== []) {
            $body .= "\n## Rules\n\n";
            foreach ($result->rules as $rule) {
                $line = '- ' . self::neutralise($rule['rule']);
                if (isset($urls[$rule['commentId']])) {
                    $line .= sprintf(' — from [comment](%s)', $urls[$rule['commentId']]);
                }
                if ($rule['files'] !== []) {
                    $line .= ' (' . implode(', ', array_map(
                        static fn (string $f): string => '`' . self::neutralise($f) . '`',
                        $rule['files'],
                    )) . ')';
                }
                $body .= $line . "\n";
            }
        }

        if ($result->ignored !== []) {
            $body .= "\n## Ignored comments\n\n";
            foreach ($result->ignored as $item) {
                $link = isset($urls[$item['commentId']])
                    ? sprintf('[comment](%s)', $urls[$item['commentId']])
                    : 'comment';
                $body .= sprintf("- %s: %s\n", $link, self::neutralise($item['reason']));
            }
        }

        if ($touchesStepLogic) {
            $body .= "\n> [!NOTE]\n> Touches step logic (src/Step) — review with extra care.\n";
        }

        if ($touchesCiConfig) {
            $body .= "\n> [!NOTE]\n> Touches CI/quality-gate config — check it doesn't weaken the gates.\n";
        }

        if ($result->newFixerNeeded !== null && trim($result->newFixerNeeded) !== '') {
            $body .= "\n## New fixer suggested\n\n" . self::neutralise($result->newFixerNeeded) . "\n";
        }

        // The session job runs code the session wrote, so its CI verdict could be forged.
        $body .= "\n" . self::CI_NOTE . "\n";

        return $body;
    }

    private static function neutralise(string $text): string
    {
        return str_replace('<!--', '&lt;!--', $text);
    }
}
