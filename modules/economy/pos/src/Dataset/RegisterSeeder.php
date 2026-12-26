<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset;

use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Core\Exchange\Dataset\DatasetException;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\ButtonDocument;
use Shipard\Module\Economy\Pos\GroupDocument;
use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Texts;

/**
 * `posRegisters/NNNN-<kód>.jsonc` → kasa se skupinami a tlačítky (#224
 * U6–U8).
 *
 * Zapisuje **jen přes dokumenty**, v pořadí kasa v Konceptu → skupiny →
 * tlačítka → cílový stav kasy, celý soubor v jedné transakci (gateway bez
 * vlastní transakce — selhání vrátí kasu i se skupinami). Zámek skupin
 * a tlačítek u potvrzené kasy se tak neobchází a pravidla kasy platí jako
 * ve formuláři — kasa s kartou bez výchozího terminálu pokladny do stavu
 * V pořádku nejde a soubor je chyba.
 *
 *  - Pokladna i položky se dohledají kódem **předem**; neznámá je chyba
 *    souboru a nezapíše se nic.
 *  - Kasa s kódem, který na zdroji dat už je (i v koši), se přeskočí.
 *  - Chybějící pole obálky = výchozí hodnota sloupce.
 *  - Položka, kterou dnes nejde prodat, tlačítku nebrání (U8): tlačítko se
 *    založí se značkou {@see ButtonDocument::DATASET_KEY} a nahrání vypíše
 *    varování s důvodem z {@see ButtonAvailability}.
 */
class RegisterSeeder implements SectionSeeder
{
    /**
     * @param string|null $today dnešek pro varování o neprodejných položkách
     *        (`Y-m-d`); null = dnešek zdroje dat
     */
    public function __construct(private readonly ?string $today = null)
    {
    }

    public function section(): string
    {
        return PosRegistersSection::ID;
    }

    public function seed(SeedContext $ctx, SeedReport $report): void
    {
        $section = $this->section();
        $files = $ctx->reader->listFiles($section);
        if ($files === []) {
            return;
        }

        $references = new ReferenceResolver($ctx->db, $ctx->tables);
        // Prodejnost položek čte až první zapsaná kasa.
        $availability = null;
        $texts = Texts::of($ctx->config);

        foreach ($files as $rel) {
            try {
                $file = $ctx->reader->readJsonc($rel);
                $plan = $this->plan($ctx, $references, $file);
                if (is_string($plan)) {
                    $report->skipped($section, "{$rel}: {$plan}");
                    continue;
                }
                NestedTransaction::run($ctx->db, fn () => $this->write($ctx, $plan));
            } catch (\Throwable $e) {
                $report->failed($section, "{$rel}: {$e->getMessage()}");
                continue;
            }
            $report->ok($section);

            $availability ??= $this->availability($ctx);
            $availability->preload(array_merge([], ...array_map(
                static fn (array $group): array => array_map(static fn (array $b): int => $b['data']['item'], $group['buttons']),
                $plan['groups'],
            )));
            foreach ($plan['groups'] as $group) {
                foreach ($group['buttons'] as $button) {
                    $state = $availability->of($button['data']['item'], (string) ($button['data']['ask'] ?? ButtonDocument::ASK_NONE));
                    if ($state->reason !== null) {
                        $report->warning(
                            "{$rel}: tlačítko položky {$button['item']} ve skupině „{$group['name']}“ dnes nejde prodat — "
                            . ButtonAvailability::reasonLabel($texts, $state->reason),
                        );
                    }
                }
            }
        }
    }

    /** Prodejnost položek k dnešku — táž třída jako při uložení tlačítka ve formuláři. */
    protected function availability(SeedContext $ctx): ButtonAvailability
    {
        return ButtonAvailability::create(
            $ctx->dsConnection,
            $ctx->config,
            $ctx->dsConfig,
            new SettingsStore($ctx->dsConnection),
            $this->today ?? date('Y-m-d'),
        );
    }

    /**
     * Co se má zapsat — všechno dohledané předem, bez zápisu.
     *
     * @param array<string, mixed> $file
     * @return string|array{
     *     register: array<string, mixed>, state: int,
     *     groups: list<array{name: string, buttons: list<array{item: string, data: array<string, mixed>}>}>
     * } důvod přeskočení, nebo plán zápisu
     */
    private function plan(SeedContext $ctx, ReferenceResolver $references, array $file): string|array
    {
        $register = $file['register'] ?? null;
        if (!is_array($register)) {
            throw new DatasetException('chybí objekt register');
        }
        $code = trim((string) ($register['code'] ?? ''));
        if ($code === '') {
            throw new DatasetException('kasa nemá kód');
        }
        $existing = $ctx->db->fetch(
            'SELECT [id], [docState] FROM %n WHERE [code] = %s ORDER BY [id] LIMIT 1',
            RegisterDocument::TABLE,
            $code,
        );
        if ($existing !== null) {
            return "kasa s kódem '{$code}' na tomto zdroji dat už je"
                . ((int) $existing['docState'] === RegisterDocument::STATE_TRASH ? ' (v koši)' : '');
        }

        $stateName = (string) ($register['state'] ?? RegisterEnvelope::STATE_DRAFT);
        $state = RegisterEnvelope::STATES[$stateName] ?? throw new DatasetException("neznámý stav kasy '{$stateName}'");

        $data = self::defaults($ctx->tables[RegisterDocument::TABLE] ?? null, RegisterEnvelope::REGISTER_FIELDS);
        foreach (RegisterEnvelope::REGISTER_FIELDS as $field => $column) {
            if (array_key_exists($field, $register)) {
                $data[$column] = self::columnValue($register[$field]);
            }
        }
        $data['cash_desk'] = self::reference(
            $references,
            RegisterEnvelope::CASH_DESKS_TABLE,
            $register['cashDesk'] ?? null,
            'pokladna',
        );
        $data['docState'] = RegisterDocument::STATE_DRAFT;

        $groups = [];
        $unknownItems = [];
        foreach ((array) ($file['groups'] ?? []) as $group) {
            $buttons = [];
            foreach ((array) ($group['buttons'] ?? []) as $button) {
                $item = trim((string) ($button['item'] ?? ''));
                try {
                    $itemId = self::reference($references, RegisterEnvelope::ITEMS_TABLE, $item, 'položka');
                } catch (DatasetException $e) {
                    $unknownItems[$item] = $e->getMessage();
                    continue;
                }
                $buttonData = ['item' => $itemId];
                foreach (RegisterEnvelope::BUTTON_FIELDS as $field => $column) {
                    if (array_key_exists($field, $button)) {
                        $buttonData[$column] = self::columnValue($button[$field]);
                    }
                }
                $buttons[] = ['item' => $item, 'data' => $buttonData];
            }
            $groups[] = ['name' => (string) ($group['name'] ?? ''), 'buttons' => $buttons];
        }
        if ($unknownItems !== []) {
            throw new DatasetException(implode('; ', $unknownItems));
        }

        return ['register' => $data, 'state' => $state, 'groups' => $groups];
    }

    /**
     * Zápis jedné kasy — volá se uvnitř transakce; výjimka vrátí všechno.
     *
     * @param array{
     *     register: array<string, mixed>, state: int,
     *     groups: list<array{name: string, buttons: list<array{item: string, data: array<string, mixed>}>}>
     * } $plan
     */
    private function write(SeedContext $ctx, array $plan): void
    {
        $registers = self::gateway($ctx, RegisterDocument::TABLE);
        $groups = self::gateway($ctx, GroupDocument::TABLE);
        $buttons = self::gateway($ctx, ButtonDocument::TABLE);

        $registerId = self::save($registers, $plan['register'], 'kasa');
        foreach ($plan['groups'] as $group) {
            $groupId = self::save(
                $groups,
                [GroupDocument::REGISTER_COLUMN => $registerId, 'name' => $group['name']],
                "skupina „{$group['name']}“",
            );
            foreach ($group['buttons'] as $button) {
                self::save(
                    $buttons,
                    [ButtonDocument::GROUP_COLUMN => $groupId, ButtonDocument::DATASET_KEY => true] + $button['data'],
                    "tlačítko položky {$button['item']} ve skupině „{$group['name']}“",
                );
            }
        }
        if ($plan['state'] !== RegisterDocument::STATE_DRAFT) {
            self::save($registers, ['id' => $registerId, 'docState' => $plan['state']], 'kasa');
        }
    }

    /**
     * Výchozí hodnoty sloupců, které obálka smí vynechat — dokument kasy
     * počítá pravidla nad daty, ne nad výchozími hodnotami databáze.
     *
     * @param array<string, string> $fields pole obálky → sloupec
     * @return array<string, mixed>
     */
    private static function defaults(?TableDefinition $def, array $fields): array
    {
        $defaults = [];
        foreach ($def?->columns ?? [] as $column) {
            if ($column->default !== null && in_array($column->id, $fields, true)) {
                $defaults[$column->id] = $column->default;
            }
        }
        return $defaults;
    }

    private static function columnValue(mixed $value): mixed
    {
        return is_bool($value) ? (int) $value : $value;
    }

    /** @throws DatasetException odkaz chybí, není na zdroji dat nebo není jednoznačný */
    private static function reference(ReferenceResolver $references, string $table, mixed $value, string $what): int
    {
        if (!is_string($value) || trim($value) === '') {
            throw new DatasetException("{$what}: chybí kód");
        }
        try {
            return $references->resolveByKey($table, $value);
        } catch (ReferenceException $e) {
            throw new DatasetException(match ($e->errorCode) {
                ReferenceException::NOT_FOUND => "{$what} '{$value}' na tomto zdroji dat není",
                ReferenceException::AMBIGUOUS => "{$what} '{$value}' není jednoznačná (" . count($e->ids) . ' záznamů)',
                default => "{$what} '{$value}': {$e->getMessage()}",
            });
        }
    }

    /**
     * Gateway bez vlastní transakce: běžná by svým `begin` transakci souboru
     * tiše potvrdila a selhaná kasa by po sobě nechala skupiny a tlačítka.
     */
    private static function gateway(SeedContext $ctx, string $table): TableGateway
    {
        if (!isset($ctx->tables[$table])) {
            throw new DatasetException("tabulka {$table} na tomto zdroji dat není");
        }
        return TransactionlessTableGateway::forTable(
            $table, $ctx->db, $ctx->registry, $ctx->config, $ctx->dsConfig, $ctx->tables, $ctx->dispatcher,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return int id uloženého záznamu
     * @throws DatasetException dokument uložení odmítl
     */
    private static function save(TableGateway $gateway, array $data, string $what): int
    {
        $result = $gateway->saveDocument($data);
        if (!$result->isSuccess()) {
            $message = $result->getErrorMessage();
            if ($message === null && $result->getValidation() !== null) {
                $message = implode('; ', array_map(
                    static fn ($error): string => $error->message,
                    $result->getValidation()->getErrors(),
                ));
            }
            throw new DatasetException("{$what}: " . ($message ?? 'uložení selhalo'));
        }
        return (int) ($result->getData()['id'] ?? $data['id'] ?? 0);
    }
}
