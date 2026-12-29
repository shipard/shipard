<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Viewer\Detail\ActionsContent;
use Shipard\Module\Economy\Accounting\Actions\SetItemAccountAction;
use Shipard\Module\Economy\Items\ItemsWithoutAccount;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Karta **Doplnit účty položek** stránky Převod dat (#225 D9): účetní
 * položky převedené bez účtu — Položky se bez Dokladů převádějí s prázdným
 * účtem (#225 D7) a doplnit ho jde až potom, výběrem v řádku.
 *
 * **Není to krok plánu.** Na dokončení převodu nemá vliv: nečte ji Další
 * krok, stav plánu ani přechod do ostrého provozu.
 *
 * Stavy: *čeká* (Položky ještě nejsou převedené — tlumená), *zbývá*
 * (tabulka nejvýš {@see ROWS} položek seřazených podle účtu ve starém
 * systému, aby šly stejné případy za sebou) a *hotovo*. Které položky to
 * jsou, říká jediné pravidlo {@see ItemsWithoutAccount} — totéž co filtr
 * „Účetní bez účtu“ v Položkách.
 */
final class ItemAccountsCard
{
    public const string ID = 'itemAccounts';
    /** Nejvýš kolik položek tabulka karty ukáže. */
    public const int ROWS = 50;

    public const string AREA_ITEMS = 'items';
    public const string AREA_ACCOUNTS = 'accounts';
    public const string AREA_ITEM_KINDS = 'itemKinds';
    public const string ITEMS_VIEWER = 'economy.items';
    public const string ITEM_KINDS_VIEWER = 'economy.items.kinds';
    /** Hodnota filtru „Účetní bez účtu“ seznamu Položky. */
    public const array ITEMS_FILTER = ['account' => 'missing'];

    public function __construct(
        private readonly PageContext $ctx,
        private readonly FeedTexts $texts,
        private readonly AreaTelling $telling,
    ) {
    }

    /**
     * Týká se karta tohoto převodu? Položky se převádějí a jejich odkaz na
     * účet smí zůstat prázdný (Doklady se nepřevádějí); zdroj dat má
     * u položky sloupec účtu.
     */
    public static function applies(PlanStatus $plan, array $tables): bool
    {
        $items = $plan->area(self::AREA_ITEMS);
        if ($items === null || $items->mode === AreaMode::Skip || !ItemsWithoutAccount::applies($tables)) {
            return false;
        }
        $modeOf = static fn (string $areaId): AreaMode => $plan->area($areaId)?->mode ?? AreaMode::Skip;
        return in_array(self::AREA_ACCOUNTS, $items->area->softReferences($modeOf), true);
    }

    /** Jsou Položky převedené — karta má co ukázat? */
    public static function converted(PlanStatus $plan): bool
    {
        return in_array($plan->area(self::AREA_ITEMS)?->state, [AreaState::Ready, AreaState::Done], true);
    }

    /**
     * Kolik účetních položek zbývá doplnit; `null` = karta se převodu
     * netýká, nebo Položky ještě nejsou převedené.
     */
    public function remaining(PlanStatus $plan): ?int
    {
        return self::applies($plan, $this->ctx->tables) && self::converted($plan)
            ? ItemsWithoutAccount::count($this->ctx->db)
            : null;
    }

    /**
     * Věta na řádek oblasti Položky (#225 D16): kolik účetních položek je
     * po převodu bez účtu a že účet jde doplnit později — na kartě níž.
     * `null` u jiné oblasti, před převodem Položek a když žádná nezbývá.
     */
    public function rowNote(AreaStatus $area, PlanStatus $plan): ?string
    {
        if ($area->area->id !== self::AREA_ITEMS) {
            return null;
        }
        $remaining = (int) $this->remaining($plan);
        return $remaining === 0 ? null : $this->texts->t(
            'itemAccounts.rowNote',
            'Accounting items without an account: {count, number} — you can fill the account in later.',
            ['count' => $remaining],
        );
    }

    /**
     * Karta stránky; `null` = převodu se netýká.
     *
     * @param int|null $remaining výsledek {@see remaining()} — stránka ho čte jednou
     */
    public function card(PlanStatus $plan, ?int $remaining): ?PageCard
    {
        if (!self::applies($plan, $this->ctx->tables)) {
            return null;
        }
        $title = $this->texts->t('card.itemAccounts', 'Fill in the accounts of items');
        if ($remaining === null) {
            return new PageCard(
                id: self::ID,
                title: $title,
                badges: [[
                    'label' => $this->texts->t('card.waitingFor', 'Waiting for: {steps}', ['steps' => (string) $plan->area(self::AREA_ITEMS)?->area->name]),
                    'style' => 'neutral',
                ]],
                muted: true,
                body: new PageCardBody(content: ['type' => 'text', 'text' => $this->texts->t(
                    'itemAccounts.waiting',
                    'The items are not converted yet. Once they are, the accounting items without an account show up here.',
                )]),
            );
        }
        if ($remaining === 0) {
            return new PageCard(
                id: self::ID,
                title: $title,
                subtitle: $this->texts->t('itemAccounts.done', 'Every accounting item has an account.'),
                badges: [['label' => $this->texts->t('card.done', 'Finished'), 'style' => 'success']],
                tone: PageCard::TONE_SUCCESS,
                lazy: true,
            );
        }
        return new PageCard(
            id: self::ID,
            title: $title,
            subtitle: $this->texts->t('itemAccounts.why', 'A document with such an item is not posted correctly until you fill in the account.'),
            badges: [[
                'label' => $this->texts->t('itemAccounts.remaining', 'Remaining: {count}', ['count' => $this->telling->count($remaining)]),
                'style' => 'warning',
            ]],
            lazy: true,
        );
    }

    /** Tělo karty; `null` = karta tělo nemá (převodu se netýká, nebo čeká). */
    public function body(PlanStatus $plan): ?PageCardBody
    {
        $remaining = $this->remaining($plan);
        if ($remaining === null) {
            return null;
        }
        $blocks = [];
        if ($remaining === 0) {
            $blocks[] = ['type' => 'text', 'text' => $this->texts->t('itemAccounts.done', 'Every accounting item has an account.')];
        } else {
            // Proč účet doplnit, říká podtitul karty — tělo ho neopakuje.
            array_push($blocks, ...$this->rebuildNotice($plan->area(self::AREA_ACCOUNTS)));
            $blocks[] = $this->table($plan);
            if ($remaining > self::ROWS) {
                $blocks[] = ['type' => 'hint', 'text' => $this->texts->t('itemAccounts.more', 'The first {shown} of {count} items are shown.', [
                    'shown' => self::ROWS,
                    'count' => $this->telling->count($remaining),
                ])];
            }
            $blocks[] = ActionsContent::block([[
                'id'      => 'openItemsWithoutAccount',
                'label'   => $this->texts->t('itemAccounts.showAll', 'Show all in Items'),
                'kind'    => 'open_viewer',
                'variant' => 'secondary',
                'target'  => ['viewerId' => self::ITEMS_VIEWER, 'filters' => self::ITEMS_FILTER, 'layout' => 'grid'],
            ]]);
        }
        array_push($blocks, ...$this->skippedRules($plan->area(self::AREA_ITEM_KINDS)));

        return new PageCardBody(content: ['type' => 'composite', 'blocks' => $blocks]);
    }

    /**
     * Dokud oblast Účty není hotová, účet doplněný na kartě položky
     * nepřežije Přestavět z rozhodnutí — výběr v mapě účtů ano.
     *
     * @return list<array<string, mixed>>
     */
    private function rebuildNotice(?AreaStatus $accounts): array
    {
        if ($accounts === null || $accounts->locked) {
            return [];
        }
        $blocks = [[
            'type' => 'notice',
            'tone' => 'warning',
            'text' => $this->texts->t(
                'itemAccounts.rebuild',
                'An account filled in here does not survive Rebuild from decisions — a choice in the map of accounts does. Decide the accounts in the map first where you can.',
            ),
        ]];
        $link = $this->telling->chooseTargetsAction($accounts) ?? $this->telling->openEntriesAction($accounts);
        if ($link !== null) {
            $blocks[] = ActionsContent::block([$link]);
        }
        return $blocks;
    }

    /**
     * Pravidla účtování druhů položek, která převod přeskočil, protože
     * jejich účet zůstal prázdný.
     *
     * @return list<array<string, mixed>>
     */
    private function skippedRules(?AreaStatus $kinds): array
    {
        $skipped = $kinds?->diff?->skippedChildren() ?? 0;
        if ($skipped === 0) {
            return [];
        }
        return [
            ['type' => 'text', 'text' => $this->texts->t(
                'itemAccounts.skippedRules',
                'Posting rules skipped because of a missing account: {count}.',
                ['count' => $this->telling->count($skipped)],
            )],
            ActionsContent::block([[
                'id'      => 'openItemKinds',
                'label'   => $this->texts->t('itemAccounts.openKinds', 'Item kinds'),
                'kind'    => 'open_viewer',
                'variant' => 'secondary',
                'target'  => ['viewerId' => self::ITEM_KINDS_VIEWER],
            ]]),
        ];
    }

    /**
     * Tabulka položek bez účtu: Kód, Název, účet ve starém systému a výběr
     * účtu. Starý účet je odkaz položky mapy Položek do mapy Účtů — čte se
     * z hodnot, které dodal konektor.
     *
     * @return array<string, mixed>
     */
    private function table(PlanStatus $plan): array
    {
        $itemsMap = (int) ($plan->area(self::AREA_ITEMS)?->map['id'] ?? 0);
        $accountsMap = (int) ($plan->area(self::AREA_ACCOUNTS)?->map['id'] ?? 0);
        $path = '$.' . ItemsWithoutAccount::COLUMN . '.key';
        $items = $this->ctx->db->fetchAll(
            'SELECT i.`id`, i.`code`, i.`name`, JSON_UNQUOTE(JSON_EXTRACT(e.`create_values`, %s)) AS `old_key`'
            . ' FROM `' . ItemsWithoutAccount::TABLE . '` i'
            . ' LEFT JOIN `' . MapStore::ENTRIES . '` e ON e.`map` = %i AND e.`source_key` = i.`source_ref` AND i.`source_kind` LIKE %s'
            . ' WHERE ' . ItemsWithoutAccount::condition('i.')
            // Položky se stejným starým účtem za sebou; bez starého účtu na konec.
            . ' ORDER BY `old_key` IS NULL, `old_key`, i.`code`, i.`id` LIMIT %i',
            $path,
            $itemsMap,
            'import.%',
            self::ROWS,
        );

        $oldKeys = array_values(array_unique(array_filter(array_map(
            static fn (array $item): string => (string) ($item['old_key'] ?? ''),
            $items,
        ), static fn (string $key): bool => $key !== '')));
        $oldLabels = [];
        if ($oldKeys !== [] && $accountsMap > 0) {
            foreach ($this->ctx->db->fetchAll(
                'SELECT `source_key`, `source_label` FROM `' . MapStore::ENTRIES . '` WHERE `map` = %i AND `source_key` IN %in',
                $accountsMap,
                $oldKeys,
            ) as $entry) {
                // Popis položky mapy klíč zpravidla nese („518100 — Služby“) — nepřidává se podruhé.
                $label = trim((string) ($entry['source_label'] ?? ''));
                $oldLabels[(string) $entry['source_key']] = $label !== '' ? $label : (string) $entry['source_key'];
            }
        }

        $placeholder = $this->texts->t('itemAccounts.choose', 'Choose an account');
        $rows = [];
        foreach ($items as $item) {
            $oldKey = (string) ($item['old_key'] ?? '');
            $rows[] = [
                'code'    => (string) ($item['code'] ?? ''),
                'name'    => (string) ($item['name'] ?? ''),
                'old'     => $oldKey === '' ? '' : ($oldLabels[$oldKey] ?? $oldKey),
                'account' => $this->ctx->choiceCell(
                    ItemsWithoutAccount::TABLE,
                    (int) $item['id'],
                    SetItemAccountAction::ID,
                    SetItemAccountAction::FIELD,
                    ['table' => SetItemAccountAction::ACCOUNTS, 'filter' => SetItemAccountAction::LOOKUP_FILTER],
                    placeholder: $placeholder,
                ) ?? '',
            ];
        }

        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'code', 'label' => $this->texts->t('itemAccounts.column.code', 'Code')],
                ['id' => 'name', 'label' => $this->texts->t('itemAccounts.column.name', 'Name')],
                ['id' => 'old', 'label' => $this->texts->t('itemAccounts.column.old', 'Account in the old system')],
                ['id' => 'account', 'label' => $this->texts->t('itemAccounts.column.account', 'Account')],
            ],
            'rows'    => $rows,
        ];
    }
}
