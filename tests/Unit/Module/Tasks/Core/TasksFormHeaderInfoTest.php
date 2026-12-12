<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Tasks\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Tasks\Core\TasksForm;

/**
 * Hlavička formuláře úkolu: název a termín. Priorita po přestavbě (#199 D3)
 * není — hodnota ze starého záznamu se v hlavičce neobjeví.
 */
class TasksFormHeaderInfoTest extends TestCase
{
    private function form(): TasksForm
    {
        return new TasksForm('tasks_core_tasks');
    }

    public function testEmptyTitleReturnsNull(): void
    {
        $this->assertNull($this->form()->buildHeaderInfo(['due_date' => '2024-05-15']));
    }

    public function testWhitespaceOnlyTitleReturnsNull(): void
    {
        $this->assertNull($this->form()->buildHeaderInfo(['title' => '   ']));
    }

    public function testMinimalRecordOnlyTitle(): void
    {
        $info = $this->form()->buildHeaderInfo(['title' => 'Zavolat účetní']);

        $this->assertNotNull($info);
        $this->assertSame('Zavolat účetní', $info->title);
        $this->assertSame([], $info->info);
        $this->assertSame('list-check', $info->icon);
        $this->assertSame([], $info->summary);
    }

    public function testDueDateInInfo(): void
    {
        $info = $this->form()->buildHeaderInfo([
            'title'    => 'Zavolat účetní',
            'due_date' => '2024-05-15',
        ]);

        $this->assertNotNull($info);
        $this->assertSame([['label' => 'Termín', 'value' => '2024-05-15']], $info->info);
    }

    public function testLegacyPriorityIsNotShown(): void
    {
        $info = $this->form()->buildHeaderInfo([
            'title'    => 'Zavolat účetní',
            'priority' => 'high',
        ]);

        $this->assertNotNull($info);
        $this->assertSame([], $info->info);
    }

    public function testEmptyDueDateSkipped(): void
    {
        foreach (['', null] as $empty) {
            $info = $this->form()->buildHeaderInfo(['title' => 'Zavolat účetní', 'due_date' => $empty]);

            $this->assertNotNull($info);
            $this->assertSame([], $info->info);
        }
    }

    public function testMalformedDueDateKeepsValue(): void
    {
        $info = $this->form()->buildHeaderInfo([
            'title'    => 'Zavolat účetní',
            'due_date' => 'not-a-date',
        ]);

        // Hodnota, která datem není, se vrací beze změny (DisplayDate, #133 D73).
        $this->assertNotNull($info);
        $this->assertSame([['label' => 'Termín', 'value' => 'not-a-date']], $info->info);
    }

    public function testNumberPrefixesTitle(): void
    {
        $info = $this->form()->buildHeaderInfo(['title' => 'Zavolat účetní', 'number' => 14]);

        $this->assertNotNull($info);
        $this->assertSame('#14 Zavolat účetní', $info->title);
    }

    public function testDefinitionHasCreateLabelAndClosesOnCreate(): void
    {
        $definition = $this->form()->buildFormDefinition([], true)->toArray();

        // Bez zkompilované konfigurace anglický fallback katalogu.
        $this->assertSame('Create task', $definition['create_label']);
        $this->assertTrue($definition['close_on_create']);
        $this->assertSame(['basic', 'attachments'], array_column($definition['tabs'], 'id'));
        $this->assertArrayNotHasKey('attachment_preview', $definition, 'úkol náhled přílohy vedle polí nemá (#202 D168)');
    }

    public function testDefinitionFieldsAreTitleDescriptionAssigneeAndDueDate(): void
    {
        $definition = $this->form()->buildFormDefinition([], true);
        $elements = $definition->tabs[0]->sections[0]->columns[0]->elements;

        $this->assertSame(['input', 'input', 'inline'], array_map(static fn ($e): string => $e->type, $elements));
        $this->assertSame('markdown', $elements[1]->inputType);
        $this->assertSame(['title', 'description'], [$elements[0]->column, $elements[1]->column]);

        $inline = $elements[2]->elements;
        $this->assertSame(['assignee', 'due_date'], array_map(static fn ($e): ?string => $e->column, $inline));
        $this->assertSame('select', $inline[0]->type);
        $this->assertFalse($inline[0]->required, 'úkol bez řešitele je v pořádku');
        $this->assertSame('Unassigned', $inline[0]->placeholder);
    }
}
