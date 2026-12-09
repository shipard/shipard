<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core;

use Dibi\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Tasks\Core\TaskDocument;

/**
 * Dokument úkolu (#199 U4, U5): události do časové osy, čas uzavření,
 * pořadové číslo a validace. Zápisy mimo vlastní řádek jdou švy
 * {@see RecordingTaskDocument} — test vidí jejich pořadí.
 */
class TaskDocumentTest extends TestCase
{
    private const OPEN = [
        'id' => 14, 'number' => 14, 'title' => 'Dodat dodatky smluv', 'description' => 'Popis',
        'assignee' => null, 'due_date' => null, 'closed_at' => null, 'docState' => 10,
    ];

    /** @return array{0: array<string, mixed>, 1: RecordingTaskDocument} data po uložení a dokument */
    private function save(array $data, ?array $original, ?RecordingTaskDocument $doc = null): array
    {
        $doc ??= new RecordingTaskDocument();
        $doc->beforeSave($data, $original);
        $doc->afterPersist(['id' => $original['id'] ?? 21] + $data);
        return [$data, $doc];
    }

    // ── Založení ────────────────────────────────────────────────────────────

    public function testNewTaskGetsNumberAndStartsOpen(): void
    {
        [$data, $doc] = $this->save(['title' => 'Nový úkol', 'docState' => 40, 'number' => 99], null);

        $this->assertSame(10, $data['docState']);
        $this->assertArrayNotHasKey('number', $data);
        $this->assertArrayNotHasKey('closed_at', $data);
        $this->assertNull($doc->getStateTransition());
        $this->assertNotEmpty($data['created']);
        $this->assertSame($data['created'], $data['modified']);
        $this->assertSame([['number', 21, 1]], $doc->writes);
    }

    public function testAssigneeAtCreationIsAnEventDueDateIsNot(): void
    {
        [, $doc] = $this->save(['title' => 'Nový úkol', 'assignee' => '5', 'due_date' => '2026-12-12'], null);

        $this->assertSame([
            ['number', 21, 1],
            ['event', 21, 'assigned', ['assignee' => 5]],
        ], $doc->writes);
    }

    public function testNumberCollisionIsRetriedOnce(): void
    {
        $doc = new RecordingTaskDocument();
        $doc->collisions = 1;

        $this->save(['title' => 'Nový úkol'], null, $doc);

        $this->assertSame([['number', 21, 2]], $doc->writes);
    }

    public function testSecondNumberCollisionFailsTheSave(): void
    {
        $doc = new RecordingTaskDocument();
        $doc->collisions = 2;

        $this->expectException(UniqueConstraintViolationException::class);
        $this->save(['title' => 'Nový úkol'], null, $doc);
    }

    // ── Uložení existujícího úkolu ──────────────────────────────────────────

    public function testEventsFollowTheOrderAssigneeDueDateState(): void
    {
        [$data, $doc] = $this->save(
            ['assignee' => 7, 'due_date' => '2026-12-12', 'docState' => 40] + self::OPEN,
            self::OPEN,
        );

        $this->assertSame([
            ['event', 14, 'assigned', ['assignee' => 7]],
            ['event', 14, 'dueDate', ['dueDate' => '2026-12-12']],
            ['event', 14, 'resolved', null],
        ], $doc->writes);
        $this->assertNotEmpty($data['closed_at']);
        $this->assertSame(['old' => 10, 'new' => 40], $doc->getStateTransition());
    }

    public function testEditingTitleAndDescriptionLeavesTheTimelineAlone(): void
    {
        [$data, $doc] = $this->save(['title' => 'Jiný název', 'description' => 'Jiný popis'] + self::OPEN, self::OPEN);

        $this->assertSame([], $doc->writes);
        $this->assertNotEmpty($data['modified']);
        $this->assertArrayNotHasKey('created', $data);
    }

    public function testSameValuesInOtherTypesAreNotAChange(): void
    {
        $original = ['assignee' => 5, 'due_date' => new \DateTimeImmutable('2026-12-12 00:00:00')] + self::OPEN;

        [, $doc] = $this->save(['assignee' => '5', 'due_date' => '2026-12-12'] + self::OPEN, $original);

        $this->assertSame([], $doc->writes);
    }

    public function testUnassignAndClearedDueDate(): void
    {
        $original = ['assignee' => 5, 'due_date' => '2026-12-12'] + self::OPEN;

        [$data, $doc] = $this->save(['assignee' => 0, 'due_date' => ''] + self::OPEN, $original);

        $this->assertNull($data['assignee']);
        $this->assertNull($data['due_date']);
        $this->assertSame([
            ['event', 14, 'unassigned', null],
            ['event', 14, 'dueDateCleared', null],
        ], $doc->writes);
    }

    public function testPayloadWithoutAssigneeAndDueDateIsNotAChange(): void
    {
        $original = ['assignee' => 5, 'due_date' => '2026-12-12'] + self::OPEN;

        [, $doc] = $this->save(['id' => 14, 'title' => 'Jen název', 'docState' => 10], $original);

        $this->assertSame([], $doc->writes);
    }

    public function testClosingAsNotPlanned(): void
    {
        [$data, $doc] = $this->save(['docState' => 70] + self::OPEN, self::OPEN);

        $this->assertSame([['event', 14, 'notPlanned', null]], $doc->writes);
        $this->assertNotEmpty($data['closed_at']);
    }

    public function testReopeningClearsClosedAt(): void
    {
        $closed = ['docState' => 40, 'closed_at' => '2026-12-05 10:00:00'] + self::OPEN;

        [$data, $doc] = $this->save(['docState' => 10] + $closed, $closed);

        $this->assertNull($data['closed_at']);
        $this->assertSame([['event', 14, 'reopened', null]], $doc->writes);
    }

    public function testCommentIsWrittenBeforeTheEventAndNeverReachesTheRow(): void
    {
        [$data, $doc] = $this->save(
            ['docState' => 40, TaskDocument::COMMENT_KEY => "  Hotovo, podepsáno.\n"] + self::OPEN,
            self::OPEN,
        );

        $this->assertArrayNotHasKey(TaskDocument::COMMENT_KEY, $data);
        $this->assertSame([
            ['comment', 14, 'Hotovo, podepsáno.'],
            ['event', 14, 'resolved', null],
        ], $doc->writes);
    }

    public function testEmptyCommentIsNotWritten(): void
    {
        [$data, $doc] = $this->save(['docState' => 40, TaskDocument::COMMENT_KEY => '   '] + self::OPEN, self::OPEN);

        $this->assertArrayNotHasKey(TaskDocument::COMMENT_KEY, $data);
        $this->assertSame([['event', 14, 'resolved', null]], $doc->writes);
    }

    public function testNumberOfAnExistingTaskNeverChanges(): void
    {
        [$data, $doc] = $this->save(['number' => 99] + self::OPEN, self::OPEN);

        $this->assertSame(14, $data['number']);
        $this->assertSame([], $doc->writes);
    }

    public function testPendingWritesDoNotLeakIntoTheNextSave(): void
    {
        $doc = new RecordingTaskDocument();
        $data = ['docState' => 40] + self::OPEN;
        $doc->beforeSave($data, self::OPEN);

        // Druhé uložení týmž dokumentem bez změny — událost z prvního se nezapíše.
        $this->save(self::OPEN, self::OPEN, $doc);

        $this->assertSame([], $doc->writes);
    }

    // ── Validace ────────────────────────────────────────────────────────────

    /** @return list<string> sloupce s chybou */
    private function invalidColumns(array $data, ?RecordingTaskDocument $doc = null): array
    {
        $result = ($doc ?? new RecordingTaskDocument())->validate($data);
        return array_map(static fn($error): string => $error->column, $result->getErrors());
    }

    public function testTitleIsRequiredAndLimited(): void
    {
        $this->assertSame(['title'], $this->invalidColumns(['title' => '  ']));
        $this->assertSame(['title'], $this->invalidColumns(['title' => str_repeat('á', 201)]));
        $this->assertSame([], $this->invalidColumns(['title' => str_repeat('á', 200)]));
    }

    public function testPartialUpdateDoesNotNeedTitle(): void
    {
        $this->assertSame([], $this->invalidColumns(['id' => 14, 'docState' => 40]));
        $this->assertSame(['title'], $this->invalidColumns(['id' => 14, 'title' => '']));
    }

    public function testDueDateMustBeADate(): void
    {
        $this->assertSame(['due_date'], $this->invalidColumns(['title' => 'Úkol', 'due_date' => 'zítra']));
        $this->assertSame(['due_date'], $this->invalidColumns(['title' => 'Úkol', 'due_date' => '2026-02-30']));
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'due_date' => '2026-12-12']));
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'due_date' => new \DateTimeImmutable()]));
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'due_date' => null]));
    }

    public function testAssigneeMustBeAnActiveUser(): void
    {
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'assignee' => 5]));
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'assignee' => null]));
        $this->assertSame([], $this->invalidColumns(['title' => 'Úkol', 'assignee' => '']));
        $this->assertSame(['assignee'], $this->invalidColumns(['title' => 'Úkol', 'assignee' => 99]));
    }

    public function testStoredInactiveAssigneeStillPasses(): void
    {
        $doc = new RecordingTaskDocument();
        $doc->storedAssignee = 99;

        $this->assertSame([], $this->invalidColumns(['id' => 14, 'title' => 'Úkol', 'assignee' => 99], $doc));
        // Jiný neaktivní uživatel už ne.
        $this->assertSame(['assignee'], $this->invalidColumns(['id' => 14, 'title' => 'Úkol', 'assignee' => 98], $doc));
    }

    // ── Přechody v nabídce ──────────────────────────────────────────────────

    public function testNewTaskOffersNoTransitions(): void
    {
        $doc = new RecordingTaskDocument();
        $transitions = [['state' => 40], ['state' => 70]];

        $this->assertSame([], $doc->filterStateTransitions($transitions, ['docState' => 10]));
        $this->assertSame($transitions, $doc->filterStateTransitions($transitions, ['id' => 14, 'docState' => 10]));
    }

    public function testDateKey(): void
    {
        $this->assertSame('2026-12-12', TaskDocument::dateKey('2026-12-12 08:00:00'));
        $this->assertNull(TaskDocument::dateKey(''));
        $this->assertNull(TaskDocument::dateKey(null));
        $this->assertNull(TaskDocument::dateKey('12. 12. 2026'));
    }
}

/** Dokument se zápisy zaznamenanými do pole místo databáze. */
class RecordingTaskDocument extends TaskDocument
{
    /** @var list<array<int, mixed>> */
    public array $writes = [];

    /** Kolikrát má zápis čísla skončit duplicitním klíčem. */
    public int $collisions = 0;

    public ?int $storedAssignee = null;

    private int $next = 1;

    protected function nextNumber(): int
    {
        return $this->next++;
    }

    protected function storeNumber(int $taskId, int $number): void
    {
        if ($this->collisions > 0) {
            $this->collisions--;
            throw new UniqueConstraintViolationException('Duplicate entry');
        }
        $this->writes[] = ['number', $taskId, $number];
    }

    protected function writeComment(int $taskId, string $text): void
    {
        $this->writes[] = ['comment', $taskId, $text];
    }

    protected function writeEvent(int $taskId, string $event, ?array $data): void
    {
        $this->writes[] = ['event', $taskId, $event, $data];
    }

    protected function storedAssignee(int $taskId): ?int
    {
        return $this->storedAssignee;
    }

    protected function isAssignableUser(int $userId): bool
    {
        return in_array($userId, [5, 7], true);
    }
}
