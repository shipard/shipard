<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormHeaderInfo;
use Shipard\Core\Form\TableForm;

class TasksForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    ->input('title', required: true)
                    ->markdown('description')
                    ->date('due_date')
            ->build();

        return new FormDefinition(
            table:    $this->table,
            title:    'Úkol',
            titleNew: 'Nový úkol',
            tabs:     [$basic],
        );
    }

    /**
     * Strukturovaná hlavička úkolu.
     *
     *   ┌──┐ Zavolat účetní o uzávěrce
     *   │☑ │ Termín 15.05.2024
     *   └──┘
     *
     *   - title  = title úkolu, fallback na formDef.title („Úkol")
     *   - info[] = termín (pokud je vyplněný)
     *   - icon   = stejná jako u vieweru úkolů
     *   - summary = prázdný (úkoly nemají totals)
     *
     * @param array<string, mixed> $data
     */
    public function buildHeaderInfo(array $data): ?FormHeaderInfo
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $info = [];

        $dueDate = $this->formatDate($data['due_date'] ?? null) ?? '';
        if ($dueDate !== '') {
            $info[] = ['label' => 'Termín', 'value' => $dueDate];
        }

        return new FormHeaderInfo(
            title: $title,
            info: $info,
            icon: 'list-check',
        );
    }
}
