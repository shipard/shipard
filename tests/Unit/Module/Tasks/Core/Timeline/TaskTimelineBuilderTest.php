<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core\Timeline;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Tasks\Core\TaskTexts;
use Shipard\Module\Tasks\Core\Timeline\TaskTimelineBuilder;

/**
 * Blok časové osy úkolu (#199 U7): popis jako první položka, komentáře
 * s právem úpravy jen pro autora, věty událostí složené z údajů a katalogu,
 * pole pro komentář podle stavu úkolu.
 */
class TaskTimelineBuilderTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../../modules/tasks/core';

    private const USERS = [5 => 'Anna Nová', 7 => 'Petr Svoboda'];

    private function config(string $language): ConfigRuntime
    {
        $catalog = JsoncParser::parseFile(self::MODULE . '/config/viewerDetailLabels.jsonc');
        foreach ($catalog['texts'] as $key => $entry) {
            $catalog['texts'][$key] = ['name' => $entry['name:' . $language]];
        }
        $states = JsoncParser::parseFile(self::MODULE . '/config/docStatesTasks.jsonc');
        foreach ($states as $id => $state) {
            $states[$id]['actionName'] = $state['actionName:' . $language];
        }
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            [TaskTexts::CFG_ITEM, $catalog],
            ['tasks.core.docStatesTasks', $states],
            ['tasks.core.timelineEvents', JsoncParser::parseFile(self::MODULE . '/config/timelineEvents.jsonc')],
        ]);
        return $config;
    }

    /** @param list<array<string, mixed>> $rows */
    private function builder(array $rows, ?int $userId = 5, string $language = 'cs', bool $withConfig = true): TaskTimelineBuilder
    {
        return new class(
            $this->createMock(DataSourceConnection::class),
            $withConfig ? $this->config($language) : null,
            $language,
            $userId,
            $rows,
            self::USERS,
        ) extends TaskTimelineBuilder {
            /** @var list<list<int>> */
            public array $nameQueries = [];

            public function __construct(
                DataSourceConnection $db,
                ?ConfigRuntime $config,
                string $language,
                ?int $userId,
                private readonly array $testRows,
                private readonly array $testUsers,
            ) {
                parent::__construct($db, $config, $language, $userId);
            }

            protected function rows(int $taskId): array
            {
                return $this->testRows;
            }

            protected function userNames(array $ids): array
            {
                $this->nameQueries[] = $ids;
                return array_intersect_key($this->testUsers, array_flip($ids));
            }
        };
    }

    /** @return array<string, mixed> */
    private static function task(int $state = 10, string $description = 'Popis **úkolu**'): array
    {
        return [
            'id' => 3, 'number' => 14, 'title' => 'Zavolat', 'description' => $description,
            'docState' => $state, 'created_by' => 7, 'created' => '2026-12-02 10:14:00',
        ];
    }

    /** @return array<string, mixed> */
    private static function row(int $id, string $kind, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'kind' => $kind, 'event' => null, 'author' => 5,
            'created' => new \DateTimeImmutable('2026-12-03 09:40:00'), 'text' => null, 'edited' => null, 'data' => null,
        ];
    }

    public function testDescriptionIsTheFirstItem(): void
    {
        $aside = ['type' => 'properties', 'groups' => []];
        $block = $this->builder([])->block(self::task(), $aside);

        $this->assertSame('task-timeline', $block['type']);
        $this->assertSame(3, $block['taskId']);
        $this->assertSame($aside, $block['aside']);
        $this->assertSame([[
            'id'       => 'description',
            'kind'     => 'description',
            'author'   => 'Petr Svoboda',
            'initials' => 'PS',
            'at'       => '2026-12-02T10:14:00',
            'atText'   => '02.12.2026 10:14',
            'text'     => 'Popis **úkolu**',
            'label'    => 'popis úkolu',
        ]], $block['items']);
        $this->assertSame(
            ['edited' => 'upraveno', 'edit' => 'Upravit', 'save' => 'Uložit', 'cancel' => 'Zrušit'],
            $block['labels'],
        );
    }

    public function testEmptyDescriptionHasPlaceholderText(): void
    {
        $item = $this->builder([])->block(self::task(description: '  '), [])['items'][0];

        $this->assertSame('', $item['text']);
        $this->assertSame('Bez popisu.', $item['emptyText']);
    }

    public function testCommentsCanBeEditedByTheirAuthorOnly(): void
    {
        $rows = [
            self::row(51, 'comment', ['author' => 5, 'text' => 'Můj komentář']),
            self::row(52, 'comment', ['author' => 7, 'text' => 'Cizí', 'edited' => '2026-12-03 10:00:00']),
        ];
        $items = $this->builder($rows)->block(self::task(), [])['items'];

        $this->assertSame([
            'id' => 51, 'kind' => 'comment', 'author' => 'Anna Nová', 'initials' => 'AN',
            'at' => '2026-12-03T09:40:00', 'atText' => '03.12.2026 09:40', 'text' => 'Můj komentář',
            'edited' => false, 'canEdit' => true,
        ], $items[1]);
        $this->assertFalse($items[2]['canEdit']);
        $this->assertTrue($items[2]['edited']);

        // Bez přihlášeného uživatele nejde upravit nic a komentovat také ne.
        $anonymous = $this->builder($rows, null)->block(self::task(), []);
        $this->assertFalse($anonymous['items'][1]['canEdit']);
        $this->assertFalse($anonymous['composer']['canComment']);
    }

    public function testEventSentencesAreComposedFromDataWithoutGender(): void
    {
        $rows = [
            self::row(60, 'event', ['event' => 'assigned', 'data' => '{"assignee":7}']),
            self::row(61, 'event', ['event' => 'unassigned']),
            self::row(62, 'event', ['event' => 'dueDate', 'data' => ['dueDate' => '2026-12-12']]),
            self::row(63, 'event', ['event' => 'dueDateCleared']),
            self::row(64, 'event', ['event' => 'resolved']),
            self::row(65, 'event', ['event' => 'notPlanned']),
            self::row(66, 'event', ['event' => 'reopened']),
        ];
        $items = array_slice($this->builder($rows)->block(self::task(), [])['items'], 1);

        $this->assertSame(
            [
                'řešitel: Petr Svoboda', 'řešitel odebrán', 'termín: 12.12.2026', 'termín odebrán',
                'uzavřeno jako vyřešené', 'uzavřeno bez řešení', 'znovu otevřeno',
            ],
            array_column($items, 'text'),
        );
        $this->assertSame(['user', 'user', 'calendar', 'calendar', 'check', 'ban', 'rotate'], array_column($items, 'icon'));
        $this->assertSame('event', $items[0]['kind']);
        $this->assertSame('Anna Nová', $items[0]['author']);
        $this->assertSame('03.12.2026 09:40', $items[0]['atText']);
        $this->assertArrayNotHasKey('canEdit', $items[0]);
    }

    public function testUnknownUsersAndEventsDoNotBreakTheTimeline(): void
    {
        $rows = [
            self::row(60, 'event', ['event' => 'assigned', 'author' => 99, 'data' => '{"assignee":98}']),
            self::row(61, 'event', ['event' => 'somethingNew', 'author' => null]),
            self::row(62, 'event', ['event' => 'assigned', 'data' => 'not json']),
        ];
        $items = $this->builder($rows)->block(['created_by' => null] + self::task(), [])['items'];

        $this->assertSame('neznámý uživatel', $items[0]['author']);
        $this->assertSame('neznámý uživatel', $items[1]['author']);
        $this->assertSame('řešitel: neznámý uživatel', $items[1]['text']);
        $this->assertSame('somethingNew', $items[2]['text']);
        $this->assertSame('info', $items[2]['icon']);
        $this->assertSame('řešitel: neznámý uživatel', $items[3]['text']);
    }

    public function testUserNamesAreLoadedByOneQuery(): void
    {
        $builder = $this->builder([
            self::row(51, 'comment', ['author' => 5, 'text' => 'a']),
            self::row(60, 'event', ['event' => 'assigned', 'author' => 5, 'data' => '{"assignee":7}']),
        ]);
        $builder->block(self::task(), []);

        $this->assertSame([[7, 5]], $builder->nameQueries);
    }

    public function testComposerOffersClosingOfAnOpenTask(): void
    {
        $composer = $this->builder([])->block(self::task(10), [])['composer'];

        $this->assertSame([
            'canComment'  => true,
            // První akce je hlavní část děleného tlačítka, další jeho nabídka (D20).
            'actions'     => [
                [
                    'id' => 'close', 'close' => 'resolved',
                    'label' => 'Uzavřít jako vyřešené', 'labelWithText' => 'Komentovat a uzavřít',
                ],
                [
                    'id' => 'closeNotPlanned', 'close' => 'notPlanned',
                    'label' => 'Uzavřít bez řešení', 'labelWithText' => 'Komentovat a uzavřít bez řešení',
                ],
            ],
            'submitLabel' => 'Komentovat',
            'placeholder' => 'Napište komentář…',
        ], $composer);
    }

    public function testComposerOffersReopeningOfAClosedTask(): void
    {
        foreach ([40, 70] as $state) {
            $composer = $this->builder([])->block(self::task($state), [])['composer'];

            $this->assertSame([[
                'id' => 'reopen', 'reopen' => true,
                'label' => 'Znovu otevřít', 'labelWithText' => 'Komentovat a znovu otevřít',
            ]], $composer['actions']);
        }
    }

    public function testEnglishAndMissingConfigurationFallBackToEnglish(): void
    {
        $rows = [self::row(62, 'event', ['event' => 'dueDate', 'data' => '{"dueDate":"2026-12-12"}'])];

        foreach ([$this->builder($rows, 5, 'en'), $this->builder($rows, 5, 'en', false)] as $builder) {
            $block = $builder->block(self::task(), []);

            $this->assertSame('due date: 2026-12-12', $block['items'][1]['text']);
            $this->assertSame('task description', $block['items'][0]['label']);
            $this->assertSame('2026-12-02 10:14', $block['items'][0]['atText']);
            $this->assertSame('Close as resolved', $block['composer']['actions'][0]['label']);
            $this->assertSame('Close as not planned', $block['composer']['actions'][1]['label']);
            $this->assertSame('Comment and close as not planned', $block['composer']['actions'][1]['labelWithText']);
            $this->assertSame('Comment', $block['composer']['submitLabel']);
        }
    }
}
