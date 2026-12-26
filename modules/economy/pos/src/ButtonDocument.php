<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;

/**
 * Tlačítko kasy (economy_pos_buttons, #222 D3, D13, U5, U6, U9, U11).
 *
 * Tlačítko patří jedné skupině a nejde přesunout; nové se řadí na konec
 * své skupiny. Nese položku, nepovinný vlastní text (prázdný = název
 * položky), barvu z palety a dotaz (nic / množství / cena). Stejná položka
 * smí být na víc tlačítkách téže kasy.
 *
 * **Na tlačítko jde dát jen položka, kterou jde dnes prodat**
 * ({@see ButtonAvailability}): u plátce s daňovou skupinou, s cenou — nebo
 * s dotazem na cenu. Hlídá se nová položka tlačítka; u nezměněné položky jen
 * cena při změně dotazu. Položka, která přestala být prodejná až potom,
 * tlačítku v ničem nebrání (U9) — úprava barvy nebo textu projde dál.
 *
 * **Nahrání datové sady prodejnost nehlídá** (#224 U8): na skutečné kase
 * taková tlačítka jsou a sada se nahrává i po letech, kdy daňová skupina
 * kód mít nemusí. Seeder kasy posílá značku {@see self::DATASET_KEY}
 * a důvod vypíše jako varování; formulář ji poslat neumí (klíč s podtržítkem
 * pustí jen jako virtuální pole, které formulář tlačítka nemá).
 *
 * Vlastní stavy tlačítko nemá: že ho jde měnit jen u kasy v Konceptu
 * a V opravě, drží {@see ButtonLockProvider}.
 */
class ButtonDocument extends Document
{
    public const string TABLE = 'economy_pos_buttons';
    public const string GROUP_COLUMN = 'button_group';
    public const string COLORS_CFG = 'economy.pos.buttonColors';
    public const string ASKS_CFG = 'economy.pos.buttonAsks';

    public const string ASK_NONE = 'none';
    public const string COLOR_DEFAULT = 'gray';
    public const int LABEL_MAX_LENGTH = 40;

    /** Značka v datech: tlačítko zakládá nahrání datové sady (#224 U8). */
    public const string DATASET_KEY = '_dataset';

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        $id = !empty($data['id']) ? (int) $data['id'] : null;
        $original = $id !== null ? $this->loadButtonRow($id) : null;
        $effective = static fn(string $column): mixed
            => array_key_exists($column, $data) ? $data[$column] : ($original[$column] ?? null);

        $groupId = (int) ($effective(self::GROUP_COLUMN) ?? 0);
        if ($groupId <= 0) {
            $result->addError(self::GROUP_COLUMN, 'Tlačítko musí patřit skupině', 'required');
            return $result;
        }
        if ($original !== null && $groupId !== (int) ($original[self::GROUP_COLUMN] ?? 0)) {
            $result->addError(self::GROUP_COLUMN, 'Tlačítko nejde přesunout do jiné skupiny', 'invalid');
            return $result;
        }
        if (!$this->groupExists($groupId)) {
            $result->addError(self::GROUP_COLUMN, 'Skupina tlačítka neexistuje', 'invalid');
            return $result;
        }

        if (mb_strlen(trim((string) ($effective('label') ?? ''))) > self::LABEL_MAX_LENGTH) {
            $result->addError(
                'label',
                sprintf('Text tlačítka smí mít nejvýš %d znaků', self::LABEL_MAX_LENGTH),
                'too_long',
            );
        }

        $color = (string) ($effective('color') ?? self::COLOR_DEFAULT);
        if (!$this->isOffered(self::COLORS_CFG, $color)) {
            $result->addError('color', 'Neznámá barva tlačítka', 'invalid');
        }
        $ask = (string) ($effective('ask') ?? self::ASK_NONE);
        if (!$this->isOffered(self::ASKS_CFG, $ask)) {
            $result->addError('ask', 'Neznámý dotaz tlačítka', 'invalid');
        }

        $itemId = (int) ($effective('item') ?? 0);
        if ($itemId <= 0) {
            $result->addError('item', 'Položka je povinná', 'required');
            return $result;
        }

        // Sada tlačítko zakládá, i když položku dnes prodat nejde (#224 U8).
        if (!empty($data[self::DATASET_KEY])) {
            return $result;
        }

        $itemChanged = $original === null || $itemId !== (int) ($original['item'] ?? 0);
        $askChanged = $original !== null && $ask !== (string) ($original['ask'] ?? self::ASK_NONE);
        $state = $itemChanged || $askChanged ? $this->availability()?->of($itemId, $ask) : null;
        if ($state !== null && $itemChanged && $state->reason !== null) {
            $result->addError(
                'item',
                ButtonAvailability::refusal(Texts::of($this->config), $state->reason),
                'item_' . $state->reason,
            );
        } elseif ($state !== null && !$itemChanged && $state->exists && $state->price === null && $ask !== ButtonAvailability::ASK_PRICE) {
            // U nezměněné položky jen cena: ostatní důvody tlačítku nebrání (U9).
            $result->addError(
                'ask',
                ButtonAvailability::refusal(Texts::of($this->config), ButtonAvailability::NO_PRICE),
                'item_' . ButtonAvailability::NO_PRICE,
            );
        }

        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        // Značka sady není sloupec — do databáze nesmí.
        unset($data[self::DATASET_KEY]);

        if (array_key_exists('label', $data)) {
            $label = trim((string) ($data['label'] ?? ''));
            $data['label'] = $label !== '' ? $label : null;
        }
        $this->assignOrderPosition($data, $originalData, self::TABLE, self::GROUP_COLUMN);
    }

    /** Hodnota je v nabídce cfgItem; bez zkompilované konfigurace se nabídka nehlídá. */
    private function isOffered(string $cfgItem, string $value): bool
    {
        $offer = $this->config?->cfgItem($cfgItem);
        return !is_array($offer) || $offer === [] || isset($offer[$value]);
    }

    // ── DB a služby (přepsatelné v testech) ─────────────────────────────────

    /** Prodejnost položek k dnešku; `null` bez databáze nebo konfigurace — pak se nehlídá. */
    protected function availability(): ?ButtonAvailability
    {
        if ($this->db === null || $this->config === null) {
            return null;
        }
        return ButtonAvailability::create(
            new DataSourceConnection($this->db),
            $this->config,
            $this->dsConfig,
            $this->settings,
            $this->currentTime()->format('Y-m-d'),
        );
    }

    /** @return ?array<string, mixed> uložený řádek tlačítka, null = nové */
    protected function loadButtonRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row === null || $row === false ? null : $row->toArray();
    }

    protected function groupExists(int $groupId): bool
    {
        if ($this->db === null) {
            return true;
        }
        return (bool) $this->db->fetchSingle('SELECT 1 FROM %n WHERE [id] = %i', GroupDocument::TABLE, $groupId);
    }
}
