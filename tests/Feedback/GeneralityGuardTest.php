<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\GeneralityGuard;
use App\Feedback\SessionResult;
use PHPUnit\Framework\TestCase;

final class GeneralityGuardTest extends TestCase
{
    /** @param list<string> $added */
    private static function diff(
        string $path,
        array $added,
        string $context = ' keep',
        string $removed = '-old',
    ): string {
        $n = count($added);
        return "diff --git a/$path b/$path\n--- a/$path\n+++ b/$path\n@@ -1,2 +1," . ($n + 1) . " @@\n"
            . $context . "\n" . $removed . "\n"
            . implode("\n", array_map(static fn (string $l): string => '+' . $l, $added)) . "\n";
    }

    private static function session(string $title = 'ok', bool $steps = false): SessionResult
    {
        return new SessionResult(true, $title, [], [], null, $steps);
    }

    /**
     * @param list<string> $terms
     * @param list<string> $newFiles
     * @return list<string>
     */
    private static function violations(
        string $diff,
        array $terms = ['drachenfunke'],
        ?SessionResult $r = null,
        array $newFiles = [],
    ): array {
        return GeneralityGuard::check($diff, $newFiles, $terms, $r ?? self::session())->violations;
    }

    public function testCleanDiffPasses(): void
    {
        $report = GeneralityGuard::check(self::diff('src/A.php', ['$x = 1;']), [], ['drachenfunke'], self::session());

        self::assertTrue($report->ok());
        self::assertFalse($report->touchesStepLogic);
    }

    public function testForbiddenTermInAddedLineFails(): void
    {
        $v = self::violations(self::diff('src/A.php', ['// see drachenfunke here']));

        self::assertSame(['forbidden term "drachenfunke" in src/A.php'], $v);
    }

    public function testMessageNeverContainsLineContent(): void
    {
        $v = self::violations(self::diff('src/A.php', ['SECRETWORD drachenfunke SECRETWORD']));

        self::assertStringNotContainsString('SECRETWORD', implode(' ', $v));
    }

    public function testAddedLineStartingWithPlusPlusIsStillChecked(): void
    {
        self::assertSame(
            ['forbidden term "drachenfunke" in src/A.php'],
            self::violations(self::diff('src/A.php', ['++ drachenfunke'])),
        );
    }

    public function testWordBoundary(): void
    {
        self::assertSame([], self::violations(self::diff('src/A.php', ['drachenfunkeish', 'my_drachenfunke', 'drachenfunke2'])));
        self::assertNotSame([], self::violations(self::diff('src/A.php', ['Drachenfunke.'])));
        self::assertNotSame([], self::violations(self::diff('src/A.php', ['drachenfunke-service'])));
    }

    public function testCaseInsensitive(): void
    {
        self::assertNotSame([], self::violations(self::diff('src/A.php', ['DRACHENFUNKE'])));
    }

    public function testTermInSessionTextFails(): void
    {
        $v = self::violations(self::diff('src/A.php', ['$x = 1;']), ['drachenfunke'], self::session('Fix the Drachenfunke thing'));

        self::assertSame(['forbidden term "drachenfunke" in session output'], $v);
    }

    public function testWorkflowPathRejected(): void
    {
        self::assertSame(
            ['path not allowed: .github/workflows/x.yml'],
            self::violations(self::diff('.github/workflows/x.yml', ['on: push'])),
        );
    }

    public function testComposerJsonRejected(): void
    {
        self::assertNotSame([], self::violations(self::diff('composer.json', ['{}'])));
        self::assertNotSame([], self::violations(self::diff('composer.lock', ['{}'])));
        self::assertNotSame([], self::violations(self::diff('src/Pipeline/StepRegistry.php', ['//'])));
        self::assertNotSame([], self::violations(self::diff('bin/ci/artifact.sh', ['x'])));
        self::assertNotSame([], self::violations(self::diff('var/x', ['x'])));
    }

    public function testGitAndAgentConfigRejected(): void
    {
        self::assertSame(
            ['path not allowed: .gitattributes'],
            self::violations(self::diff('.gitattributes', ['* filter=x'])),
        );
        self::assertSame(
            ['path not allowed: src/.gitattributes'],
            self::violations(self::diff('src/.gitattributes', ['* diff=x'])),
        );
        self::assertSame(['path not allowed: .gitmodules'], self::violations(self::diff('.gitmodules', ['[x]'])));
        self::assertSame(
            ['path not allowed: .claude/settings.json'],
            self::violations(self::diff('.claude/settings.json', ['{}'])),
        );
        self::assertSame([], self::violations(self::diff('docs/gitattributes.md', ['x'])));
    }

    public function testNestedComposerJsonIsNotRejected(): void
    {
        self::assertSame([], self::violations(self::diff('tests/fixtures/composer.json', ['{}'])));
    }

    public function testDeletedProtectedFileRejected(): void
    {
        $diff = 'diff --git a/.github/workflows/upgrade.yml b/.github/workflows/upgrade.yml' . "\n"
            . 'deleted file mode 100644' . "\n" . '--- a/.github/workflows/upgrade.yml' . "\n"
            . '+++ /dev/null' . "\n" . '@@ -1,1 +0,0 @@' . "\n" . '-on: push' . "\n";

        self::assertSame(['path not allowed: .github/workflows/upgrade.yml'], self::violations($diff));
    }

    public function testRenameChecksOldAndNewPath(): void
    {
        $diff = "diff --git a/composer.json b/src/Step/Moved.php\nsimilarity index 100%\n"
            . "rename from composer.json\nrename to src/Step/Moved.php\n";

        $report = GeneralityGuard::check($diff, [], [], self::session());

        self::assertContains('path not allowed: composer.json', $report->violations);
        self::assertTrue($report->touchesStepLogic);

        $into = implode("\n", [
            'diff --git a/src/Util.php b/bin/Util.php',
            'similarity index 100%',
            'rename from src/Util.php',
            'rename to bin/Util.php',
            '',
        ]);
        self::assertSame(['path not allowed: bin/Util.php'], self::violations($into));
    }

    public function testPureModeChangeOfProtectedPathRejected(): void
    {
        $diff = "diff --git a/bin/console b/bin/console\nold mode 100644\nnew mode 100755\n";

        self::assertSame(['path not allowed: bin/console'], self::violations($diff));
    }

    public function testQuotedPathFailsClosed(): void
    {
        $p = '"a/.github/we\\"ird"';
        $q = '"b/.github/we\\"ird"';
        $diff = "diff --git $p $q\n--- $p\n+++ $q\n@@ -1 +1 @@\n-a\n+b\n";

        self::assertNotSame([], self::violations($diff));
    }

    public function testNewStepFileRejected(): void
    {
        $diff = self::diff('src/Step/NewStep.php', ['<?php']);

        $report = GeneralityGuard::check($diff, ['src/Step/NewStep.php'], [], self::session());

        self::assertSame(['new step file not allowed: src/Step/NewStep.php'], $report->violations);
        self::assertTrue($report->touchesStepLogic);
    }

    public function testNewStepFileWithoutDiffHunkStillRejected(): void
    {
        $report = GeneralityGuard::check('', [], [], self::session());
        self::assertTrue($report->ok());

        $report = GeneralityGuard::check('', ['src/Step/Empty.php'], [], self::session());

        self::assertSame(['new step file not allowed: src/Step/Empty.php'], $report->violations);
    }

    public function testEditingExistingStepFlagsButPasses(): void
    {
        $diff = self::diff('src/Step/Existing.php', ['$x = 1;']);
        $report = GeneralityGuard::check($diff, [], ['drachenfunke'], self::session());

        self::assertTrue($report->ok());
        self::assertTrue($report->touchesStepLogic);
    }

    public function testSessionDeclaredStepLogicIsCarried(): void
    {
        $report = GeneralityGuard::check('', [], [], self::session('ok', true));

        self::assertTrue($report->touchesStepLogic);
    }

    public function testEmptyTermIsIgnored(): void
    {
        self::assertSame([], self::violations(self::diff('src/A.php', ['x']), ['']));
    }

    public function testBinaryChangeRejected(): void
    {
        $diff = "diff --git a/src/A.php b/src/A.php\nindex 1..2 100644\n"
            . "Binary files a/src/A.php and b/src/A.php differ\n";

        self::assertSame(['binary change not allowed: src/A.php'], self::violations($diff));
    }

    public function testTruncatedHunkIsUnparseable(): void
    {
        $diff = "diff --git a/src/A.php b/src/A.php\n--- a/src/A.php\n+++ b/src/A.php\n@@ -1,2 +1,5 @@\n keep\n+x\n";

        self::assertContains('unparseable diff', self::violations($diff));
    }

    public function testTermInTouchedPathFails(): void
    {
        self::assertSame(
            ['forbidden term "drachenfunke" in path docs/drachenfunke-service.md'],
            self::violations(self::diff('docs/drachenfunke-service.md', ['clean'])),
        );

        $rename = "diff --git a/src/Drachenfunke.php b/src/Util.php\nrename from src/Drachenfunke.php\nrename to src/Util.php\n";
        self::assertSame(['forbidden term "drachenfunke" in path src/Drachenfunke.php'], self::violations($rename));
    }

    public function testEnvFilesAreRejectedAtTheRootOnly(): void
    {
        foreach (['.env', '.env.local', '.env.dist'] as $path) {
            self::assertSame(['path not allowed: ' . $path], self::violations(self::diff($path, ['X=1'])), $path);
        }
        self::assertSame([], self::violations(self::diff('docs/.env.example', ['X=1'])));
        self::assertSame([], self::violations(self::diff('.envrc-notes.md', ['X=1'])));
    }

    public function testQualityGateConfigIsFlaggedNotRejected(): void
    {
        foreach (['phpunit.xml.dist', 'phpstan.neon.dist', 'phpstan-dev.neon', 'phpcs.xml.dist'] as $path) {
            $report = GeneralityGuard::check(self::diff($path, ['x']), [], ['drachenfunke'], self::session());
            self::assertTrue($report->ok(), $path);
            self::assertTrue($report->touchesCiConfig, $path);
        }
        $other = GeneralityGuard::check(self::diff('config/phpstan.neon', ['x']), [], ['drachenfunke'], self::session());
        self::assertFalse($other->touchesCiConfig);
    }

    public function testCommentCopiedIntoSessionOutputFails(): void
    {
        $rules = [['commentId' => 42, 'rule' => self::COMMENT, 'files' => []]];
        $result = new SessionResult(true, 't', $rules, [], null, false);

        $v = GeneralityGuard::check(self::diff('src/A.php', ['$x = 1;']), [], [], $result, [
            ['label' => 'comment 42', 'text' => self::COMMENT],
        ])->violations;

        self::assertSame(['verbatim text from comment 42 in session output'], $v);
    }
}
