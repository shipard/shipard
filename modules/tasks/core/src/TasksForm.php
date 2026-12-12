<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormHeaderInfo;
use Shipard\Core\Form\TableForm;
use Shipard\Module\Core\System\ActiveUsersOptions;

/**
 * Formulář úkolu (#199 U10, U11): název, popis v Markdownu, řešitel
 * a termín, přílohy. Nový úkol má na hlavním tlačítku „Založit úkol“ a po
 * založení se formulář zavře — viewer úkol vybere a ukáže jeho osu.
 */
class TasksForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    ->input('title', required: true)
                    ->markdown('description')
                    ->inline()
                        ->select(
                            'assignee',
                            options: $this->assigneeOptions($data),
                            required: false,
                            placeholder: $this->formText('tasks.core.formTexts', 'task.assigneePlaceholder', 'Unassigned'),
                        )
                        ->date('due_date')
                    ->endInline()
            ->build();

        return new FormDefinition(
            table:         $this->table,
            title:         'Úkol',
            titleNew:      'Nový úkol',
            tabs:          [$basic, $this->attachmentsTab()],
            createLabel:   $this->formText('tasks.core.formTexts', 'task.createLabel', 'Create task'),
            closeOnCreate: true,
            // Bez náhledu přílohy vedle polí, stejně jako detail (#202 D168).
            attachmentPreview: false,
        );
    }

    /**
     * Nabídka řešitelů: aktivní uživatelé a uložený řešitel, i kdyby už
     * aktivní nebyl (jinak by ho select při uložení tiše vyprázdnil).
     *
     * @param array<string, mixed> $data
     * @return list<array{value: int, label: string}>
     */
    private function assigneeOptions(array $data): array
    {
        if ($this->db === null) {
            return [];
        }
        return ActiveUsersOptions::forForm($this->db, $data['assignee'] ?? null, $this->language);
    }

    /**
     * Strukturovaná hlavička úkolu: číslo a název, v údajích termín.
     *
     * @param array<string, mixed> $data
     */
    public function buildHeaderInfo(array $data): ?FormHeaderInfo
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $number = (int) ($data['number'] ?? 0);
        if ($number > 0) {
            $title = '#' . $number . ' ' . $title;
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
