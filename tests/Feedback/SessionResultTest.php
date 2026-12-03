<?php

declare(strict_types=1);

namespace App\Tests\Feedback;

use App\Feedback\SessionResult;
use PHPUnit\Framework\TestCase;

final class SessionResultTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/fb-out-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testLoadsValidFile(): void
    {
        file_put_contents($this->file, json_encode([
            'changed' => true,
            'title' => 'Prefer X',
            'rules' => [['commentId' => 7, 'rule' => 'Do X', 'files' => ['src/A.php']]],
            'ignored' => [['commentId' => 8, 'reason' => 'too specific']],
            'newFixerNeeded' => 'a Y fixer',
            'touchesStepLogic' => true,
        ]));

        $r = SessionResult::load($this->file);

        self::assertTrue($r->changed);
        self::assertSame('Prefer X', $r->title);
        self::assertSame([['commentId' => 7, 'rule' => 'Do X', 'files' => ['src/A.php']]], $r->rules);
        self::assertSame([['commentId' => 8, 'reason' => 'too specific']], $r->ignored);
        self::assertSame('a Y fixer', $r->newFixerNeeded);
        self::assertTrue($r->touchesStepLogic);
    }

    public function testMissingFileIsNoChange(): void
    {
        self::assertEquals(SessionResult::noChange(), SessionResult::load($this->file));
        self::assertFalse(SessionResult::noChange()->changed);
    }

    public function testInvalidJsonIsNoChange(): void
    {
        file_put_contents($this->file, '{not json');

        self::assertEquals(SessionResult::noChange(), SessionResult::load($this->file));
    }

    public function testWrongShapeIsNoChange(): void
    {
        file_put_contents(
            $this->file,
            json_encode(['changed' => 'yes', 'title' => 5, 'rules' => 'x', 'ignored' => []]),
        );

        self::assertEquals(SessionResult::noChange(), SessionResult::load($this->file));
    }

    public function testTextsCollectsFreeText(): void
    {
        file_put_contents($this->file, json_encode([
            'changed' => true,
            'title' => 'T',
            'rules' => [['commentId' => 1, 'rule' => 'R', 'files' => ['f']]],
            'ignored' => [['commentId' => 2, 'reason' => 'I']],
            'newFixerNeeded' => 'N',
            'touchesStepLogic' => false,
        ]));

        self::assertEqualsCanonicalizing(['T', 'R', 'f', 'I', 'N'], SessionResult::load($this->file)->texts());
    }
}
