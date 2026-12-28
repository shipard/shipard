<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\InputsMissing;
use Shipard\Module\Imports\Core\Maps\SkippedInputs;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Hromadné schválení návrhů jednoho druhu (#185 task U7; D40, U5) — na
 * **mapě**, nebo na **zdroji převodu** napříč všemi jeho mapami. Tatáž
 * třída je deklarovaná nad oběma tabulkami; rozsah říká tabulka záznamu.
 *
 * Položky se schvalují jedna po druhé — chyba jedné ostatní nezastaví
 * a souhrn chyb je ve výsledku. Na zdroji se vynechají mapy s politikou
 * `skip`, mapy, jejichž položky jdou jen číst (zamčená oblast, rozhodnutí
 * odvozená plánem), a položky, které v aktivním snímku chybí; potvrzení
 * tam ukáže počet podle map. Na mapě s položkami jen ke čtení se akce
 * nenabízí.
 */
abstract class ApproveProposalsAction extends ImportActionBase
{
    private const ERRORS_SHOWN = 5;

    /** @var array<string, array<string, int>> záznam → popisek mapy → počet (jedno čtení na vykreslení detailu) */
    private array $pendingMemo = [];

    /** Druh návrhu, který akce schvaluje. */
    abstract protected function proposer(): EntryProposer;

    /** @return array{string, string} klíč a anglický text popisku akce */
    abstract protected function label(): array;

    /** @return array{string, string} klíč a anglický text potvrzení na mapě s `{count}` */
    abstract protected function confirmation(): array;

    /** @return array{string, string} klíč a anglický text potvrzení na zdroji s `{count}` a `{maps}` */
    abstract protected function sourceConfirmation(): array;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return array_sum($this->pending($table, $record, $context)) > 0;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        [$labelKey, $label] = $this->label();
        $pending = $this->pending($table, $record, $context);
        if (self::onSource($table)) {
            [$confirmKey, $confirm] = $this->sourceConfirmation();
            $maps = [];
            foreach ($pending as $name => $count) {
                $maps[] = $name . ': ' . $count;
            }
            $params = ['count' => array_sum($pending), 'maps' => implode(', ', $maps)];
        } else {
            [$confirmKey, $confirm] = $this->confirmation();
            $params = ['count' => array_sum($pending)];
        }
        return new RecordActionDescriptor(
            self::text($context, $labelKey, $label),
            confirm: self::text($context, $confirmKey, $confirm, $params),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $decisions = $this->decisions($context);
        $approved = 0;
        $errors = [];
        $skipped = new SkippedInputs();
        $groups = $this->groups($table, $record, $context);
        // Potřeba položek se přepočítá jednou za celé hromadné schválení (#225 D4).
        $decisions->deferNeed(function () use ($groups, $decisions, $context, $skipped, &$approved, &$errors): void {
            foreach ($groups as ['map' => $map, 'entries' => $entries, 'prefix' => $prefix]) {
                foreach ($entries as $entry) {
                    try {
                        $decisions->approve($entry, $map, $context->userId);
                        $approved++;
                    } catch (InputsMissing $e) {
                        // Položka bez povinného vstupu založení se přeskočí (D127).
                        $skipped->add($decisions, $map, $e);
                    } catch (DecisionRefused $e) {
                        $errors[] = $prefix . $entry['source_key'] . ': ' . $e->getMessage();
                    }
                }
            }
        });

        $skippedText = $skipped->sentence($context->config);
        if ($errors === []) {
            $done = self::text($context, 'bulk.done', 'Approved entries: {count}.', ['count' => $approved]);
            return $skippedText === '' ? RecordActionResult::success($done) : RecordActionResult::warning($done . ' ' . $skippedText);
        }
        $shown = array_slice($errors, 0, self::ERRORS_SHOWN);
        if (count($errors) > self::ERRORS_SHOWN) {
            $shown[] = '…';
        }
        return RecordActionResult::warning(rtrim(self::text(
            $context,
            'bulk.partial',
            'Approved entries: {count}, failed: {failed}. {errors}',
            ['count' => $approved, 'failed' => count($errors), 'errors' => implode(' | ', $shown)],
        ) . ' ' . $skippedText));
    }

    private static function onSource(string $table): bool
    {
        return $table === RawRegistry::SOURCES;
    }

    /**
     * Položky ke schválení po mapách; na zdroji nese chyba položky i název mapy.
     *
     * @param array<string, mixed> $record řádek mapy, nebo zdroje převodu
     * @return list<array{map: array<string, mixed>, entries: list<array<string, mixed>>, prefix: string}>
     */
    private function groups(string $table, array $record, RecordActionContext $context): array
    {
        $store = $this->store($context);
        if (!self::onSource($table)) {
            $mapId = (int) ($record['id'] ?? 0);
            return $this->mapLocked($mapId, $context)
                ? []
                : [['map' => $record, 'entries' => $store->proposedBy($mapId, $this->proposer()), 'prefix' => '']];
        }
        $groups = [];
        foreach ($store->pendingBySource((int) ($record['id'] ?? 0), $this->proposer(), $this->plan($context)) as $group) {
            $groups[] = $group + ['prefix' => $this->mapLabel($record, $group['map'], $context) . ' / '];
        }
        return $groups;
    }

    /**
     * Počty položek, které akce schválí: na mapě jeden počet, na zdroji
     * podle map.
     *
     * @param array<string, mixed> $record
     * @return array<string, int> popisek mapy → počet (jen nenulové)
     */
    private function pending(string $table, array $record, RecordActionContext $context): array
    {
        $id = (int) ($record['id'] ?? 0);
        return $this->pendingMemo[$table . ':' . $id] ??= match (true) {
            self::onSource($table) => $this->sourcePending($record, $context),
            // Mapa s položkami jen ke čtení se neschvaluje.
            $this->mapLocked($id, $context) => [],
            default => array_filter(['' => $this->store($context)->proposedCounts($id)[$this->proposer()->value] ?? 0]),
        };
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, int>
     */
    private function sourcePending(array $source, RecordActionContext $context): array
    {
        $store = $this->store($context);
        $sourceId = (int) ($source['id'] ?? 0);
        $counts = $store->entryCounts($sourceId);
        $locked = $store->readOnlyMaps($this->plan($context), $sourceId);
        $pending = [];
        foreach ($store->mapsOf($sourceId) as $map) {
            if ((string) $map['policy'] === MapPolicy::Skip->value || isset($locked[(int) $map['id']])) {
                continue;
            }
            $count = ($counts[(int) $map['id']] ?? null)?->offeredProposed[$this->proposer()->value] ?? 0;
            if ($count > 0) {
                $pending[$this->mapLabel($source, $map, $context)] = $count;
            }
        }
        return $pending;
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $map
     */
    private function mapLabel(array $source, array $map, RecordActionContext $context): string
    {
        $mapId = (string) $map['map_id'];
        return $this->connectors($context)->map((string) ($source['source_kind'] ?? ''), $mapId)?->nameIn($context->language) ?? $mapId;
    }
}
