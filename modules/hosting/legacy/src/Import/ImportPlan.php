<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Import;

/**
 * Výsledek čtení a validace importního souboru (#191 D22): co se stane
 * s každým řádkem souboru, které řádky systému v souboru chybí, chyby
 * a varování. Plán s chybou se nezapisuje.
 */
final readonly class ImportPlan
{
    /**
     * @param list<ImportItem> $items
     * @param list<string> $missing `sourceId` řádků systému (mimo koš), které v souboru nejsou
     * @param list<ImportFinding> $errors
     * @param list<ImportFinding> $warnings
     */
    public function __construct(
        public string $system,
        public array $items,
        public array $missing,
        public array $errors,
        public array $warnings,
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** @return list<ImportItem> */
    public function itemsOf(string $action): array
    {
        return array_values(array_filter($this->items, static fn (ImportItem $i): bool => $i->action === $action));
    }

    /**
     * Plán s chybami zápisu (validace dokumentu při ukládání).
     *
     * @param list<ImportFinding> $errors
     */
    public function withErrors(array $errors): self
    {
        return new self($this->system, $this->items, $this->missing, [...$this->errors, ...$errors], $this->warnings);
    }

    /**
     * Výpis bez jmen a e-mailů — jen `sourceId`, sloupce a nálezy.
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $dryRun, bool $written): array
    {
        $ids = static fn (array $items): array => array_map(static fn (ImportItem $i): string => $i->sourceId, $items);
        $updated = array_map(
            static fn (ImportItem $i): array => ['sourceId' => $i->sourceId, 'columns' => $i->changedColumns],
            $this->itemsOf(ImportItem::UPDATE),
        );

        return [
            'ok' => !$this->hasErrors(),
            'dryRun' => $dryRun,
            'written' => $written,
            'system' => $this->system,
            'counts' => [
                'created' => count($this->itemsOf(ImportItem::CREATE)),
                'updated' => count($updated),
                'unchanged' => count($this->itemsOf(ImportItem::UNCHANGED)),
                'trashSkipped' => count($this->itemsOf(ImportItem::TRASH_SKIPPED)),
                'missing' => count($this->missing),
            ],
            'created' => $ids($this->itemsOf(ImportItem::CREATE)),
            'updated' => $updated,
            'trashSkipped' => $ids($this->itemsOf(ImportItem::TRASH_SKIPPED)),
            'missing' => $this->missing,
            'warnings' => array_map(static fn (ImportFinding $f): array => $f->toArray(), $this->warnings),
            'errors' => array_map(static fn (ImportFinding $f): array => $f->toArray(), $this->errors),
        ];
    }
}
