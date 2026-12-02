<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Bridge;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Reports\ReportMessageSeverity;
use Shipard\Core\Reports\ReportRow;
use Shipard\Module\Imports\Core\Bridge\BridgeComposer;
use Shipard\Module\Imports\Core\Bridge\BridgeSection;
use Shipard\Module\Imports\Core\Connector\AccountTurnover;

/**
 * Převodní můstek účtů (#185 D43, U3, U4, U7) — čisté složení řádků a zpráv
 * z obratů a položek mapy účtů. Texty bez konfigurace anglicky, stavy kódem.
 */
final class BridgeComposerTest extends TestCase
{
    private const string SOURCE = 'testSystem-1';

    /**
     * Položka mapy účtů, jak ji vrací `MapStore::entriesOf()`.
     *
     * @return array<string, mixed>
     */
    private static function entry(
        int $id,
        string $label,
        string $state,
        ?string $action = null,
        ?string $target = null,
        ?string $proposedBy = null,
        ?array $createValues = null,
    ): array {
        return [
            'id' => $id,
            'source_label' => $label,
            'state' => $state,
            'action' => $action,
            'target_ref' => $target,
            'proposed_by' => $proposedBy,
            'create_values' => $createValues,
        ];
    }

    /** @return array<string, array<string, mixed>> mapa se všemi akcemi a stavy */
    private static function entries(): array
    {
        return [
            '501100' => self::entry(1, '501100 — Materiál', 'approved', 'map', '@501000', 'sameCode'),
            '501200' => self::entry(2, '501200 — Materiál režijní', 'proposed', 'map', '@501000', 'ai'),
            '518100' => self::entry(3, '518100 — Služby', 'proposed', 'create', null, 'create', ['number' => '518100', 'name' => 'Ostatní služby']),
            '321000' => self::entry(4, '321000 — Dodavatelé', 'approved', 'map', '@321000', 'user'),
            '395000' => self::entry(5, '395000 — Vnitřní zúčtování', 'approved', 'skip', null, 'unused'),
            '799000' => self::entry(6, '799000 — Bez rozhodnutí', 'unmapped'),
        ];
    }

    /** @return list<AccountTurnover> vyrovnané obraty: MD 2 050 = D 2 050 */
    private static function turnovers(): array
    {
        return [
            new AccountTurnover('518100', 700.0, 0.0, 2),
            new AccountTurnover('501200', 250.0, 0.0, 1),
            new AccountTurnover('501100', 1000.0, 0.0, 3),
            new AccountTurnover('321000', 0.0, 2000.0, 6),
            new AccountTurnover('395000', 60.0, 0.0, 1),
            new AccountTurnover('799000', 40.0, 0.0, 1),
            // Účet, který mapa nezná vůbec.
            new AccountTurnover('999999', 0.0, 50.0, 1),
        ];
    }

    private function compose(string $show = BridgeComposer::SHOW_ALL, ?array $turnovers = null, ?array $entries = null): BridgeSection
    {
        return (new BridgeComposer())->compose(
            self::SOURCE,
            $turnovers ?? self::turnovers(),
            $entries ?? self::entries(),
            'number',
            ['501000' => 'Spotřeba materiálu', '321000' => 'Dodavatelé'],
            $show,
        );
    }

    /** @return list<string> řádky zkráceně: `druh úroveň účet|název|MD|D` */
    private static function outline(BridgeSection $section): array
    {
        return array_map(static fn (ReportRow $row): string => sprintf(
            '%s %d %s|%s|%s|%s',
            $row->kind->value,
            $row->level,
            $row->account ?? '-',
            $row->label,
            $row->values['turnover']['md'],
            $row->values['turnover']['d'],
        ), $section->rows);
    }

    public function testTurnoversAreGroupedByTheNewAccount(): void
    {
        $section = $this->compose();

        $this->assertSame([
            // Nové účty podle čísla, pod nimi staré účty podle čísla.
            'subtotal 1 321000|Dodavatelé|0|2000',
            'detail 2 321000|Dodavatelé|0|2000',
            'subtotal 1 501000|Spotřeba materiálu|1250|0',
            'detail 2 501100|Materiál|1000|0',
            'detail 2 501200|Materiál režijní|250|0',
            // „Založit“: účet vznikne pod klíčem z create_values, název odtud.
            'subtotal 1 518100|Ostatní služby (will be created)|700|0',
            'detail 2 518100|Služby|700|0',
            // Co nikam nevede.
            'subtotal 1 -|Not converted|60|0',
            'detail 2 395000|Vnitřní zúčtování|60|0',
            'subtotal 1 -|Unmapped|40|50',
            'detail 2 799000|Bez rozhodnutí|40|0',
            'detail 2 999999|Not in the account map|0|50',
            'total 0 -|Total|2050|2050',
        ], self::outline($section));

        // Zůstatek je MD − D; stav a druh návrhu jen na řádku starého účtu.
        $this->assertSame(['md' => 1250.0, 'd' => 0.0, 'balance' => 1250.0], $section->rows[2]->values['turnover']);
        $this->assertSame(['md' => 0.0, 'd' => 2000.0, 'balance' => -2000.0], $section->rows[1]->values['turnover']);
        $this->assertSame(['turnover'], array_keys($section->rows[2]->values));
        $this->assertSame(['approved', 'sameCode'], [$section->rows[3]->values['state'], $section->rows[3]->values['proposedBy']]);
        $this->assertSame(['proposed', 'ai'], [$section->rows[4]->values['state'], $section->rows[4]->values['proposedBy']]);
        $this->assertSame(['unmapped', ''], [$section->rows[11]->values['state'], $section->rows[11]->values['proposedBy']]);
    }

    public function testRowsCarryStableKeysAndALinkToTheMapEntry(): void
    {
        $rows = $this->compose()->rows;

        $this->assertSame('group:testSystem-1:target:501000', $rows[2]->key);
        $this->assertSame('entry:testSystem-1:501100', $rows[3]->key);
        $this->assertSame('group:testSystem-1:skip', $rows[7]->key);
        $this->assertSame('group:testSystem-1:unmapped', $rows[9]->key);
        $this->assertSame('total:testSystem-1', $rows[12]->key);
        $this->assertSame(count($rows), count(array_unique(array_map(static fn (ReportRow $row): ?string => $row->key, $rows))));

        // Starý účet vede na svou položku mapy; mezisoučty a účet bez položky odkaz nemají.
        $this->assertSame(
            ['kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.mapEntries', 'recordId' => 1]],
            $rows[3]->link,
        );
        $this->assertNull($rows[2]->link);
        $this->assertNull($rows[11]->link);
        $this->assertNull($rows[12]->link);
    }

    public function testChecksReportTurnoversThatLeadNowhere(): void
    {
        $notes = array_column($this->compose()->notes, null, 'code');

        $this->assertSame([BridgeComposer::CODE_UNMAPPED, BridgeComposer::CODE_SKIPPED], array_keys($notes));
        $unmapped = $notes[BridgeComposer::CODE_UNMAPPED];
        $this->assertSame(ReportMessageSeverity::Warning, $unmapped['severity']);
        $this->assertSame('Unmapped accounts with a turnover: 2 (debit 40.00, credit 50.00).', $unmapped['text']);
        // Zpráva ukazuje na řádek své skupiny.
        $this->assertSame(9, $unmapped['row']);
        $skipped = $notes[BridgeComposer::CODE_SKIPPED];
        $this->assertSame(ReportMessageSeverity::Warning, $skipped['severity']);
        $this->assertStringStartsWith('Accounts marked as not converted have a turnover in the period: 1 (debit 60.00, credit 0.00).', $skipped['text']);
        $this->assertSame(7, $skipped['row']);
    }

    public function testCleanMapHasNoMessages(): void
    {
        $section = $this->compose(turnovers: [
            new AccountTurnover('501100', 1000.0, 0.0, 3),
            new AccountTurnover('321000', 0.0, 1000.0, 2),
        ]);

        $this->assertSame([], $section->notes);
        $this->assertCount(5, $section->rows);
    }

    public function testUnbalancedSourceIsReportedOnTheTotal(): void
    {
        $section = $this->compose(turnovers: [
            new AccountTurnover('501100', 1000.0, 0.0, 3),
            new AccountTurnover('321000', 0.0, 900.5, 2),
        ]);

        $this->assertCount(1, $section->notes);
        $note = $section->notes[0];
        $this->assertSame(BridgeComposer::CODE_UNBALANCED, $note['code']);
        $this->assertSame(ReportMessageSeverity::Warning, $note['severity']);
        $this->assertSame(
            'Debit and credit turnovers of the source differ in the period: debit 1,000.00, credit 900.50, difference 99.50.',
            $note['text'],
        );
        $this->assertSame(count($section->rows) - 1, $note['row']);

        // Haléřový rozdíl ze zaokrouhlení součtů chyba není.
        $rounded = $this->compose(turnovers: [
            new AccountTurnover('501100', 1000.004, 0.0, 3),
            new AccountTurnover('321000', 0.0, 1000.0, 2),
        ]);
        $this->assertSame([], $rounded->notes);
    }

    public function testMappingToATargetThatDoesNotExistIsReported(): void
    {
        $entries = ['602000' => self::entry(9, '602000 — Tržby', 'approved', 'map', '@602999', 'user')];
        $turnovers = [new AccountTurnover('602000', 0.0, 500.0, 1), new AccountTurnover('501100', 500.0, 0.0, 1)];

        $section = $this->compose(turnovers: $turnovers, entries: $entries + self::entries());

        $this->assertContains('subtotal 1 602999|Target not found in the data source|0|500', self::outline($section));
        $codes = array_column($section->notes, 'text', 'code');
        $this->assertSame('Accounts mapped to a target that is not in the data source: 1.', $codes[BridgeComposer::CODE_TARGET_MISSING]);

        // Schválený převod na neexistující cíl je pořád k řešení.
        $issues = $this->compose(BridgeComposer::SHOW_ISSUES, $turnovers, $entries + self::entries());
        $this->assertSame([
            'subtotal 1 602999|Target not found in the data source|0|500',
            'detail 2 602000|Tržby|0|500',
            'total 0 -|Total|0|500',
        ], self::outline($issues));
    }

    public function testIssuesViewHidesApprovedAccountsButChecksEverything(): void
    {
        $section = $this->compose(BridgeComposer::SHOW_ISSUES);

        $this->assertSame([
            // Schválené 321000 a 501100 zmizely; navržené zůstávají pod svým cílem.
            'subtotal 1 501000|Spotřeba materiálu|250|0',
            'detail 2 501200|Materiál režijní|250|0',
            'subtotal 1 518100|Ostatní služby (will be created)|700|0',
            'detail 2 518100|Služby|700|0',
            // „Nepřevádět“ je k řešení i schválené — účet má obrat.
            'subtotal 1 -|Not converted|60|0',
            'detail 2 395000|Vnitřní zúčtování|60|0',
            'subtotal 1 -|Unmapped|40|50',
            'detail 2 799000|Bez rozhodnutí|40|0',
            'detail 2 999999|Not in the account map|0|50',
            // Celkem sčítá, co je vidět.
            'total 0 -|Total|1050|50',
        ], self::outline($section));
        $this->assertSame(
            [BridgeComposer::CODE_UNMAPPED => 6, BridgeComposer::CODE_SKIPPED => 4],
            array_column($section->notes, 'row', 'code'),
        );

        // Nevyrovnaný zdroj se hlásí i tady, ale ne na řádku, který úplné obraty nenese.
        $unbalanced = $this->compose(BridgeComposer::SHOW_ISSUES, [
            new AccountTurnover('501100', 1000.0, 0.0, 3),
            new AccountTurnover('799000', 0.0, 10.0, 1),
        ]);
        $notes = array_column($unbalanced->notes, null, 'code');
        $this->assertArrayHasKey(BridgeComposer::CODE_UNBALANCED, $notes);
        $this->assertNull($notes[BridgeComposer::CODE_UNBALANCED]['row']);
        $this->assertStringContainsString('debit 1,000.00, credit 10.00', $notes[BridgeComposer::CODE_UNBALANCED]['text']);
    }

    public function testApprovedCreateIsDecidedEvenBeforeTheRecordExists(): void
    {
        // Schválení „založit“ do cíle nezapisuje (D68): položka zůstává
        // `create` bez cíle a rozhodnutí je hotové.
        $entries = ['518100' => self::entry(3, '518100 — Služby', 'approved', 'create', null, 'create', ['number' => '518100', 'name' => 'Ostatní služby'])];
        $turnovers = [new AccountTurnover('518100', 700.0, 0.0, 2)];
        $composer = new BridgeComposer();

        $pending = $composer->compose(self::SOURCE, $turnovers, $entries, 'number', [], BridgeComposer::SHOW_ALL);
        $this->assertSame(
            ['subtotal 1 518100|Ostatní služby (will be created)|700|0', 'detail 2 518100|Služby|700|0', 'total 0 -|Total|700|0'],
            self::outline($pending),
        );
        // K řešení už není — zbývá jen Převést.
        $this->assertSame([], self::outline($composer->compose(self::SOURCE, $turnovers, $entries, 'number', [], BridgeComposer::SHOW_ISSUES)));

        // Po převedení nese název záznam z cíle.
        $converted = $composer->compose(self::SOURCE, $turnovers, $entries, 'number', ['518100' => 'Služby v cíli'], BridgeComposer::SHOW_ALL);
        $this->assertSame('subtotal 1 518100|Služby v cíli|700|0', self::outline($converted)[0]);
    }

    public function testEntriesWithoutAUsableTargetAreUnmapped(): void
    {
        $entries = [
            // Akce bez cíle, „založit“ bez klíče a navržené bez akce nikam nevedou.
            'A' => self::entry(1, 'A', 'proposed', 'map', null, 'ai'),
            'B' => self::entry(2, 'B', 'proposed', 'create', null, 'create', ['name' => 'Bez čísla']),
            'C' => self::entry(3, 'C', 'proposed', null),
            // Stav „nezmapováno“ má přednost před zbylou akcí.
            'D' => self::entry(4, 'D', 'unmapped', 'map', '@501000'),
        ];
        $turnovers = array_map(static fn (string $key): AccountTurnover => new AccountTurnover($key, 10.0, 10.0, 1), array_keys($entries));

        $section = $this->compose(turnovers: $turnovers, entries: $entries);

        $this->assertSame([
            'subtotal 1 -|Unmapped|40|40',
            'detail 2 A||10|10',
            'detail 2 B||10|10',
            'detail 2 C||10|10',
            'detail 2 D||10|10',
            'total 0 -|Total|40|40',
        ], self::outline($section));
        $this->assertSame('unmapped', $section->rows[4]->values['state']);
    }

    public function testNoTurnoversGiveAnEmptySection(): void
    {
        $section = $this->compose(turnovers: []);

        $this->assertSame([], $section->rows);
        $this->assertSame([], $section->notes);
    }

    public function testTotalLabelCanNameTheSource(): void
    {
        $section = (new BridgeComposer())->compose(
            self::SOURCE,
            [new AccountTurnover('501100', 5.0, 5.0, 1)],
            self::entries(),
            'number',
            ['501000' => 'Spotřeba materiálu'],
            BridgeComposer::SHOW_ALL,
            'Total testSystem-1',
        );

        $this->assertSame('Total testSystem-1', $section->rows[2]->label);
    }
}
