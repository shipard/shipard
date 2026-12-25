<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Docs\Core\PartnerBalanceResolver;

/**
 * Kasa (economy_pos_registers, #222 D2, U3, U4, U12).
 *
 *  - název je povinný a mezi nesmazanými kasami jedinečný — kasa kód nemá,
 *    rozlišuje ji název (U12);
 *  - kasa má právě jednu pokladnu: živou a v domácí měně, protože ceny
 *    položek měnu nemají a berou se v domácí (U3). Jedna pokladna smí mít
 *    víc kas;
 *  - aspoň jedna úhrada je zapnutá. Úhrada kartou chce, aby pokladna měla
 *    výchozí terminál V pořádku s osobou pro saldokonto — jinak kasu nejde
 *    dát do V pořádku (U4). Terminál vybírá {@see PartnerBalanceResolver}
 *    stejně jako doklad, dotaz se tu neopisuje.
 *
 * Kasa, která odchází do archivu nebo koše, pokladnu ani úhrady nehlídá —
 * archivovat jde i kasa, jejíž pokladna mezitím zanikla.
 *
 * Uložení přichází i jako částečná data (jen změněné sloupce), proto se
 * pravidla počítají nad uloženým řádkem doplněným o příchozí hodnoty.
 */
class RegisterDocument extends Document
{
    public const string TABLE = 'economy_pos_registers';
    public const string DOC_STATES_CFG_ITEM = 'core.system.docStatesArchive';
    public const string RECEIPT_PRINT_CFG = 'economy.pos.receiptPrintModes';
    public const string RECEIPT_WIDTH_CFG = 'economy.pos.receiptWidths';
    /** Šířka účtenky v mm, když ji kasa nemá (řádek z doby před sloupcem). */
    public const int RECEIPT_WIDTH_DEFAULT = 80;

    public const int STATE_DRAFT = 10;
    public const int STATE_CONFIRMED = 40;
    public const int STATE_ARCHIVE = 70;
    public const int STATE_EDIT = 80;
    public const int STATE_TRASH = 90;

    /** Stavy, ve kterých jde měnit skupiny a tlačítka kasy (U8). */
    public const array EDITABLE_STATES = [self::STATE_DRAFT, self::STATE_EDIT];

    /** Stavy, ve kterých kasa prodává — V pořádku i V opravě (#222 U8). */
    public const array SELLING_STATES = [self::STATE_CONFIRMED, self::STATE_EDIT];

    /** Stavy, ve kterých kasa žije (mimo archiv a koš). */
    public const array LIVE_STATES = [self::STATE_DRAFT, self::STATE_CONFIRMED, self::STATE_EDIT];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        $id = !empty($data['id']) ? (int) $data['id'] : null;
        $original = $id !== null ? $this->loadRegisterRow($id) : null;
        $effective = static fn(string $column): mixed
            => array_key_exists($column, $data) ? $data[$column] : ($original[$column] ?? null);

        $state = (int) ($effective('docState') ?? self::STATE_DRAFT);

        $name = trim((string) $effective('name'));
        if ($name === '') {
            $result->addError('name', 'Název je povinný', 'required');
        } elseif ($state !== self::STATE_TRASH && $this->countRegistersNamed($name, $id) > 0) {
            $result->addError('name', 'Kasa s tímto názvem už existuje — kasy rozlišuje název.', 'duplicate');
        }

        // Odchod do archivu a koše nic dalšího nehlídá.
        if (!in_array($state, self::LIVE_STATES, true)) {
            return $result;
        }

        $cashDeskId = (int) ($effective('cash_desk') ?? 0);
        $cashDesk = $cashDeskId > 0 ? $this->loadCashDesk($cashDeskId) : null;
        if ($cashDeskId <= 0) {
            $result->addError('cash_desk', 'Pokladna je povinná', 'required');
        } elseif ($cashDesk === null) {
            $result->addError('cash_desk', 'Pokladna neexistuje', 'invalid');
        } elseif (!in_array((int) ($cashDesk['docState'] ?? 0), self::LIVE_STATES, true)) {
            $result->addError('cash_desk', 'Pokladna je v archivu nebo smazaná — vyber jinou.', 'cash_desk_not_live');
        } else {
            $currency = strtolower(trim((string) ($cashDesk['currency'] ?? '')));
            $home = $this->homeCurrency();
            if ($currency !== $home) {
                $result->addError(
                    'cash_desk',
                    sprintf(
                        'Pokladna je v měně %s, kasa prodává v domácí měně %s — ceny položek jinou měnu nemají.',
                        strtoupper($currency),
                        strtoupper($home),
                    ),
                    'cash_desk_currency',
                );
            }
        }

        $payCash = !empty($effective('pay_cash'));
        $payCard = !empty($effective('pay_card'));
        if (!$payCash && !$payCard) {
            $result->addError('pay_cash', 'Kasa musí přijímat aspoň jednu úhradu — hotově nebo kartou.', 'no_payment');
        }

        $receiptPrint = (string) ($effective('receipt_print') ?? '');
        $modes = $this->config?->cfgItem(self::RECEIPT_PRINT_CFG);
        if ($receiptPrint !== '' && is_array($modes) && $modes !== [] && !isset($modes[$receiptPrint])) {
            $result->addError('receipt_print', 'Neznámý způsob tisku účtenky', 'invalid');
        }

        $receiptWidth = $effective('receipt_width');
        $widths = $this->config?->cfgItem(self::RECEIPT_WIDTH_CFG);
        if ($receiptWidth !== null && $receiptWidth !== '' && is_array($widths) && $widths !== [] && !isset($widths[(int) $receiptWidth])) {
            $result->addError('receipt_width', 'Neznámá šířka účtenky', 'invalid');
        }

        if ($state === self::STATE_CONFIRMED && $payCard && $cashDesk !== null && $result->isValid()) {
            $terminal = $this->defaultTerminal($cashDeskId);
            if ($terminal === null) {
                $result->addError(
                    'pay_card',
                    'Úhrada kartou chce výchozí platební terminál pokladny ve stavu V pořádku — pokladna ho nemá.',
                    'card_terminal_missing',
                );
            } elseif (empty($terminal['partner'])) {
                $result->addError(
                    'pay_card',
                    'Výchozí platební terminál pokladny nemá osobu pro saldokonto — doplň ji na terminálu.',
                    'card_terminal_partner',
                );
            }
        }

        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $this->trackStateChange($data, $originalData);

        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $data['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('notice', $data)) {
            $notice = trim((string) ($data['notice'] ?? ''));
            $data['notice'] = $notice !== '' ? $notice : null;
        }
    }

    // ── DB a nastavení (přepsatelné v testech) ──────────────────────────────

    /** Domácí měna zdroje dat (nastavení `economy.homeCurrency`, jako u dokladů). */
    protected function homeCurrency(): string
    {
        $value = $this->settings?->get('economy.homeCurrency');
        return is_string($value) && $value !== '' ? strtolower($value) : 'czk';
    }

    /** @return ?array<string, mixed> uložený řádek kasy, null = nová */
    protected function loadRegisterRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row === null || $row === false ? null : $row->toArray();
    }

    /** Počet jiných kas mimo koš se stejným názvem. */
    protected function countRegistersNamed(string $name, ?int $exceptId): int
    {
        if ($this->db === null) {
            return 0;
        }
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n WHERE [name] = %s AND [id] <> %i AND [docState] <> %i',
            self::TABLE,
            $name,
            $exceptId ?? 0,
            self::STATE_TRASH,
        );
    }

    /** @return ?array{id: int, currency: string, docState: int} pokladna, null = neexistuje */
    protected function loadCashDesk(int $id): ?array
    {
        if ($this->db === null) {
            return ['id' => $id, 'currency' => $this->homeCurrency(), 'docState' => self::STATE_CONFIRMED];
        }
        $row = $this->db->fetch(
            'SELECT [id], [currency], [docState] FROM [economy_codebooks_cash_desks] WHERE [id] = %i',
            $id,
        );
        return $row === null || $row === false ? null : $row->toArray();
    }

    /**
     * Výchozí terminál pokladny — stejný výběr jako u dokladu.
     *
     * @return array{id: int, kind: int, cash_desk: ?int, partner: ?int}|null
     */
    protected function defaultTerminal(int $cashDeskId): ?array
    {
        return new PartnerBalanceResolver($this->db, $this->config)->defaultCashDeskTerminal($cashDeskId);
    }
}
