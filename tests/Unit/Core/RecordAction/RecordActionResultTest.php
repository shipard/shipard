<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\RecordAction;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\RecordAction\RecordActionResult;

/**
 * Výsledek akce záznamu (#172 D14) a jeho obsah pro okno výsledku
 * (#220 D7): zpráva a úroveň, bloky sdíleného obsahu, blok mimo kontrakt
 * jako výjimka.
 */
final class RecordActionResultTest extends TestCase
{
    public function testFactoriesSetTheLevel(): void
    {
        $this->assertSame(['message' => 'Done', 'level' => 'success'], RecordActionResult::success('Done')->toArray());
        $this->assertSame(['message' => 'Note', 'level' => 'info'], RecordActionResult::info('Note')->toArray());
        $this->assertSame(['message' => 'Careful', 'level' => 'warning'], RecordActionResult::warning('Careful')->toArray());
    }

    public function testMessageIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordActionResult('  ');
    }

    public function testUnknownLevelIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordActionResult('Done', 'danger');
    }

    public function testResultWithoutContentHasNoContentKey(): void
    {
        $result = RecordActionResult::success('Done');

        $this->assertSame([], $result->content);
        $this->assertArrayNotHasKey('content', $result->toArray());
        $this->assertArrayNotHasKey('content', $result->withContent([])->toArray());
    }

    public function testContentIsCarriedInTheOutput(): void
    {
        $content = [
            ['type' => 'code', 'text' => 'https://example.test/app/?token=abc', 'copy' => true],
            ['type' => 'hint', 'text' => 'Shown once.'],
        ];
        $plain = RecordActionResult::warning('Link created');
        $result = $plain->withContent($content);

        $this->assertSame(
            ['message' => 'Link created', 'level' => 'warning', 'content' => $content],
            $result->toArray(),
        );
        $this->assertSame([], $plain->content, 'withContent() původní výsledek nemění');
        $this->assertSame($content, (new RecordActionResult('Link created', content: $content))->content);
    }

    public function testCompositeContentIsChecked(): void
    {
        $content = [['type' => 'composite', 'blocks' => [
            ['type' => 'heading', 'text' => 'Link'],
            ['type' => 'code', 'text' => 'abc'],
        ]]];

        $this->assertSame($content, RecordActionResult::success('Done')->withContent($content)->content);
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalidContent(): iterable
    {
        yield 'not a list' => [['first' => ['type' => 'text', 'text' => 'a']], 'must be a list of blocks'];
        yield 'block is not an array' => [['text'], 'content[0] must be an array'];
        yield 'viewer-only type' => [[['type' => 'text', 'text' => 'a'], ['type' => 'document']], "content[1] uses type 'document'"];
        yield 'block without type' => [[['text' => 'a']], "content[0] uses type ''"];
        yield 'nested viewer-only type' => [
            [['type' => 'composite', 'blocks' => [['type' => 'proposal']]]],
            "content[0] uses type 'proposal'",
        ];
        yield 'actions' => [[['type' => 'actions', 'actions' => []]], 'does not start another action'];
        yield 'nested actions' => [
            [['type' => 'composite', 'blocks' => [['type' => 'actions', 'actions' => []]]]],
            'does not start another action',
        ];
        yield 'code.copy is not a boolean' => [[['type' => 'code', 'text' => 'abc', 'copy' => 'yes']], 'code.copy must be a boolean'];
    }

    /** @param array<mixed> $content */
    #[DataProvider('invalidContent')]
    public function testInvalidContentIsAnException(array $content, string $expected): void
    {
        try {
            RecordActionResult::success('Done')->withContent($content);
            $this->fail('Neplatný obsah musí skončit výjimkou');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function testExceptionDoesNotCarryTheBlockText(): void
    {
        try {
            RecordActionResult::success('Done')->withContent([
                ['type' => 'code', 'text' => 'one-time-secret-token', 'copy' => 'yes'],
            ]);
            $this->fail('Neplatný obsah musí skončit výjimkou');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('one-time-secret-token', $e->getMessage());
        }
    }
}
