<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Tasks\Core\TasksViewer;
use Shipard\Module\Tasks\Core\TaskTexts;
use Shipard\Module\Tasks\Core\Timeline\TaskTimelineBuilder;
use Shipard\Module\Tasks\Core\TaskUsers;

/**
 * Seznam úkolů (#199 U10): záložky Otevřené / Uzavřené, filtry řešitele
 * a zakladatele, řazení podle záložky, hledání podle čísla a řádek
 * s číslem, řešitelem, počtem komentářů a termínem.
 */
class TasksViewerTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../modules/tasks/core';

    /** @var list<list<mixed>> */
    private array $queries = [];

    /** @var array<string, mixed>|null záznam, který vrátí dotaz detailu */
    private ?array $detailRecord = null;

    protected function setUp(): void
    {
        CurrentUser::set(5);
    }

    protected function tearDown(): void
    {
        CurrentUser::reset();
    }

    private function viewer(string $language = 'cs'): TasksViewer
    {
        $this->queries = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (...$args): array {
            $this->queries[] = $args;
            return [];
        });

        $catalog = JsoncParser::parseFile(self::MODULE . '/config/viewerDetailLabels.jsonc');
        foreach (['texts', 'tabs'] as $section) {
            foreach ($catalog[$section] as $key => $entry) {
                $catalog[$section][$key] = ['name' => $entry['name:' . $language]];
            }
        }
        $states = JsoncParser::parseFile(self::MODULE . '/config/docStatesTasks.jsonc');
        foreach ($states as $id => $state) {
            $states[$id]['stateName'] = $state['stateName:' . $language] ?? $state['stateName'];
        }
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [TaskTexts::CFG_ITEM, $catalog],
            ['tasks.core.docStatesTasks', $states],
        ]);

        $this->detailRecord = null;
        $db->method('fetchRow')->willReturnCallback(fn (): ?array => $this->detailRecord);

        $viewer = new class($db, 'tasks_core_tasks') extends TasksViewer {
            protected function userOptions(): array
            {
                return [['value' => 5, 'label' => 'Anna Nová'], ['value' => 7, 'label' => 'Petr Svoboda']];
            }

            protected function timelineBuilder(): TaskTimelineBuilder
            {
                return new class($this->db, $this->config, $this->language ?? 'en', 5) extends TaskTimelineBuilder {
                    protected function rows(int $taskId): array
                    {
                        return [];
                    }

                    protected function userNames(array $ids): array
                    {
                        return [7 => 'Petr Svoboda'];
                    }
                };
            }
        };
        $viewer->setConfig($config);
        $viewer->setLanguage($language);
        return $viewer;
    }

    /**
     * @param list<array{id: string, value: mixed}> $filters
     * @return array{0: string, 1: list<mixed>} SQL a parametry dotazu seznamu
     */
    private function select(?string $search, array $filters): array
    {
        $this->viewer()->selectRows($search, $filters, 0);
        $query = $this->queries[0];
        return [(string) $query[0], array_slice($query, 1)];
    }

    public function testViewGroupsAreOpenAndClosed(): void
    {
        $this->assertSame(
            [['id' => 'active', 'label' => 'Otevřené'], ['id' => 'archive', 'label' => 'Uzavřené']],
            $this->viewer()->getViewGroups(),
        );
        $this->assertSame('active', $this->viewer()->getDefaultViewGroup());
    }

    public function testFiltersAreAssigneeAndCreatedByMe(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame(['assignee', 'createdByMe'], array_column($filters, 'id'));
        $this->assertSame(['select', 'checkbox'], array_column($filters, 'type'));
        $this->assertSame('Vytvořené mnou', $filters[1]['label']);
        // Hodnoty nabídky jsou řetězce — tak je frontend posílá zpět.
        $this->assertSame(
            [
                ['value' => 'me', 'label' => 'Já'],
                ['value' => 'none', 'label' => 'Nepřiřazeno'],
                ['value' => '5', 'label' => 'Anna Nová'],
                ['value' => '7', 'label' => 'Petr Svoboda'],
            ],
            $filters[0]['options'],
        );
    }

    public function testOpenTasksAreOrderedByDueDateThenNewestNumber(): void
    {
        [$sql, $params] = $this->select(null, []);

        $this->assertStringContainsString('t.`docState` IN (%i)', $sql);
        $this->assertSame([10], $params);
        $this->assertStringContainsString(
            'ORDER BY t.`due_date` IS NULL ASC, t.`due_date` ASC, t.`number` DESC, t.`id` DESC',
            $sql,
        );
        $this->assertStringContainsString("c.`kind` = 'comment'", $sql);
    }

    public function testClosedTasksAreOrderedByClosingTime(): void
    {
        [$sql, $params] = $this->select(null, [['id' => 'viewGroup', 'value' => 'archive']]);

        $this->assertSame([40, 70], $params);
        $this->assertStringContainsString('ORDER BY t.`closed_at` DESC, t.`number` DESC', $sql);
    }

    public function testAllTabHasNoStateConditionAndOpenTasksFirst(): void
    {
        [$sql, $params] = $this->select(null, [['id' => 'viewGroup', 'value' => 'all']]);

        $this->assertStringNotContainsString('t.`docState` IN', $sql);
        $this->assertStringContainsString('u.`id` = t.`assignee` ORDER BY', $sql, 'bez podmínky WHERE');
        $this->assertSame([], $params);
        $this->assertStringContainsString('ORDER BY (t.`docState` = 10) DESC', $sql);
    }

    public function testAssigneeFilterMeNoneAndUser(): void
    {
        [$sql, $params] = $this->select(null, [['id' => 'assignee', 'value' => 'me']]);
        $this->assertStringContainsString('t.`assignee` = %i', $sql);
        $this->assertSame([10, 5], $params);

        [$sql, $params] = $this->select(null, [['id' => 'assignee', 'value' => 'none']]);
        $this->assertStringContainsString('t.`assignee` IS NULL', $sql);
        $this->assertSame([10], $params);

        [$sql, $params] = $this->select(null, [['id' => 'assignee', 'value' => '7']]);
        $this->assertStringContainsString('t.`assignee` = %i', $sql);
        $this->assertSame([10, 7], $params);

        // Hodnota mimo nabídku filtr neuplatní (a nedostane se do SQL).
        [$sql, $params] = $this->select(null, [['id' => 'assignee', 'value' => '7 OR 1=1']]);
        $this->assertStringNotContainsString('t.`assignee` =', $sql);
        $this->assertSame([10], $params);
    }

    public function testCreatedByMeFilter(): void
    {
        [$sql, $params] = $this->select(null, [['id' => 'createdByMe', 'value' => '1']]);

        $this->assertStringContainsString('t.`created_by` = %i', $sql);
        $this->assertSame([10, 5], $params);
    }

    public function testFiltersOfCurrentUserMatchNothingWithoutUser(): void
    {
        CurrentUser::reset();

        [$sql, $params] = $this->select(null, [
            ['id' => 'assignee', 'value' => 'me'],
            ['id' => 'createdByMe', 'value' => '1'],
        ]);

        $this->assertSame(2, substr_count($sql, '1=0'));
        $this->assertSame([10], $params);
    }

    public function testSearchByTextAndByNumber(): void
    {
        [$sql, $params] = $this->select('účetní', []);
        $this->assertStringContainsString('t.`title` LIKE', $sql);
        $this->assertStringContainsString('t.`description` LIKE', $sql);
        $this->assertStringNotContainsString('t.`number` =', $sql);
        $this->assertSame([10, 'účetní', 'účetní'], $params);

        foreach (['14', '#14', ' #14 '] as $search) {
            [$sql, $params] = $this->select($search, []);
            $this->assertStringContainsString('OR t.`number` = %i)', $sql);
            $this->assertSame(14, $params[3]);
        }
    }

    public function testRowShowsNumberAssigneeCommentsAndDueDate(): void
    {
        $row = $this->viewer()->renderRow([
            'id' => 3, 'number' => 14, 'title' => 'Zavolat účetní', 'docState' => 10,
            'assignee' => 7, 'assignee_name' => 'Petr Svoboda', 'assignee_login' => 'petr',
            'comments' => 3, 'due_date' => '2999-12-31',
        ]);

        $this->assertSame(3, $row['id']);
        $this->assertSame('Zavolat účetní', $row['t1']);
        $this->assertSame('PS', $row['avatar']);
        $this->assertSame(
            [
                ['text' => '#14', 'class' => 'bold'],
                ['text' => 'Petr Svoboda'],
                ['text' => '3 komentáře', 'class' => 'muted'],
                ['text' => '31.12.2999', 'class' => 'muted'],
            ],
            $row['t2'],
        );
    }

    public function testUnassignedOverdueRowWithoutComments(): void
    {
        $row = $this->viewer()->renderRow([
            'id' => 4, 'number' => 15, 'title' => 'Poslat podklady', 'docState' => 10,
            'assignee' => null, 'assignee_name' => null, 'assignee_login' => null,
            'comments' => 0, 'due_date' => new \DateTimeImmutable('2020-01-15'),
        ]);

        $this->assertArrayNotHasKey('avatar', $row);
        $this->assertSame(
            [
                ['text' => '#15', 'class' => 'bold'],
                ['text' => 'Nepřiřazeno', 'class' => 'muted'],
                ['text' => 'Po termínu 15.01.2020', 'class' => 'danger'],
            ],
            $row['t2'],
        );
    }

    public function testClosedRowHasStateTagAndIsNeverOverdue(): void
    {
        $row = $this->viewer()->renderRow([
            'id' => 5, 'number' => 16, 'title' => 'Hotovo', 'docState' => 40,
            'assignee' => 5, 'assignee_name' => '', 'assignee_login' => 'anna',
            'comments' => 1, 'due_date' => '2020-01-15',
        ]);

        $texts = array_column($row['t2'], 'text');
        $this->assertSame(['#16', 'anna', '1 komentář', '15.01.2020', 'Vyřešený'], $texts);
        $this->assertSame('AN', $row['avatar']);
        $this->assertSame('muted', $row['t2'][3]['class']);
    }

    public function testCommentCountForms(): void
    {
        $viewer = $this->viewer();
        $text = static fn (int $count): string => $viewer->renderRow([
            'id' => 1, 'number' => 1, 'title' => 'T', 'docState' => 10, 'comments' => $count,
        ])['t2'][2]['text'];

        $this->assertSame('1 komentář', $text(1));
        $this->assertSame('2 komentáře', $text(2));
        $this->assertSame('4 komentáře', $text(4));
        $this->assertSame('5 komentářů', $text(5));
        $this->assertSame('22 komentářů', $text(22));
    }

    public function testEnglishRow(): void
    {
        $row = $this->viewer('en')->renderRow([
            'id' => 4, 'number' => 15, 'title' => 'Send documents', 'docState' => 70,
            'comments' => 2, 'due_date' => '2020-01-15',
        ]);

        $this->assertSame(
            ['#15', 'Unassigned', '2 comments', '2020-01-15', 'Closed — not planned'],
            array_column($row['t2'], 'text'),
        );
    }

    /** @return array<string, mixed> */
    private static function detailRecord(array $extra = []): array
    {
        return $extra + [
            'id' => 3, 'number' => 14, 'title' => 'Zavolat účetní', 'description' => 'Popis', 'docState' => 10,
            'assignee' => 5, 'assignee_name' => 'Anna Nová', 'assignee_login' => 'anna',
            'created_by' => 7, 'creator_name' => 'Petr Svoboda', 'creator_login' => 'petr',
            'created' => '2026-12-02 10:14:00', 'modified' => '2026-12-04 08:00:00',
            'due_date' => '2999-12-31', 'closed_at' => null, 'comments' => 4,
        ];
    }

    public function testDetailHeaderHasNumberCreatorAndCommentCount(): void
    {
        $viewer = $this->viewer();
        $this->detailRecord = self::detailRecord();
        $detail = $viewer->renderDetail(3);

        $this->assertSame('Zavolat účetní', $detail['title']);
        $this->assertSame('#14 · Založil Petr Svoboda 02.12.2026 · 4 komentáře', $detail['subtitle']);
        // Otevřený úkol před termínem nemá štítek stavu ani Po termínu.
        $this->assertSame([], $detail['badges']);
    }

    public function testDetailHeaderOfOverdueTaskWithoutCreatorAndComments(): void
    {
        $viewer = $this->viewer();
        $this->detailRecord = self::detailRecord([
            'created_by' => null, 'creator_name' => null, 'creator_login' => null,
            'comments' => 0, 'due_date' => '2020-01-15',
        ]);
        $detail = $viewer->renderDetail(3);

        $this->assertSame('#14 · Založeno 02.12.2026', $detail['subtitle']);
        $this->assertSame(['Po termínu'], array_column($detail['badges'], 'label'));
    }

    public function testDetailHasTimelineTabWithTaskFactsAside(): void
    {
        $viewer = $this->viewer();
        $this->detailRecord = self::detailRecord(['docState' => 40, 'closed_at' => '2026-12-05 12:00:00']);
        $detail = $viewer->renderDetail(3);

        $this->assertSame(['task'], array_column($detail['tabs'], 'id'));
        $this->assertSame('Úkol', $detail['tabs'][0]['label']);
        $content = $detail['tabs'][0]['content'];
        $this->assertSame('task-timeline', $content['type']);
        $this->assertSame('description', $content['items'][0]['kind']);
        $this->assertSame('reopen', $content['composer']['actions'][0]['id']);

        $this->assertSame('properties', $content['aside']['type']);
        $items = $content['aside']['groups'][0]['items'];
        $this->assertSame(
            ['Anna Nová', '31.12.2999', 'Petr Svoboda', '02.12.2026 10:14', '04.12.2026 08:00', '05.12.2026 12:00'],
            array_column($items, 'value'),
        );
        $this->assertSame(['Vyřešený'], array_column($detail['badges'], 'label'));
    }

    public function testAsideOfUnassignedOpenTask(): void
    {
        $viewer = $this->viewer();
        $this->detailRecord = self::detailRecord([
            'assignee' => null, 'assignee_name' => null, 'assignee_login' => null, 'due_date' => null,
        ]);
        $items = $viewer->renderDetail(3)['tabs'][0]['content']['aside']['groups'][0]['items'];

        $this->assertSame(
            ['Nepřiřazeno', 'Petr Svoboda', '02.12.2026 10:14', '04.12.2026 08:00'],
            array_column($items, 'value'),
        );
    }

    public function testInitials(): void
    {
        $this->assertSame('PS', TaskUsers::initials('Petr Svoboda'));
        $this->assertSame('JN', TaskUsers::initials('  jan  karel   novák '));
        $this->assertSame('ŽO', TaskUsers::initials('žofie'));
        $this->assertSame('', TaskUsers::initials('  '));
        $this->assertSame('petr', TaskUsers::label('', 'petr'));
        $this->assertSame('Petr Svoboda', TaskUsers::label(' Petr Svoboda ', 'petr'));
    }
}
