<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ValueReference;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Texts;

/**
 * Nálezy zápisu akce Převést slovy (#185, `tasks/import-convert-finding-labels.md`):
 * položku jmenuje popisek a klíč zdroje, klíč v cíli jen při rozdílu,
 * problémy nesou název sloupce a výpis klíč zdroje nezdvojuje.
 */
class ConvertTellingFindingsTest extends TestCase
{
    private const ACCOUNTS = 'test_bank_accounts';
    private const ADDRESSES = 'test_addresses';

    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_test_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dsDir));
    }

    /** Katalog doplňku v češtině — jak ho po kompilaci dostane zdroj dat. */
    private function czech(): ConfigRuntime
    {
        $texts = [];
        foreach (JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/imports/core/config/texts.jsonc') as $key => $text) {
            $texts[$key] = ['name' => $text['name:cs']];
        }
        file_put_contents(
            $this->dsDir . '/config/configuration/compiled.cs.json',
            json_encode(['items' => [Texts::CFG_ITEM => $texts]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
        return ConfigRuntime::load($this->dsDir, 'cs');
    }

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $table = static fn (int $id, string $name, array $columns): TableDefinition => TableDefinition::fromArray([
            'tableId' => $id,
            'name' => $name,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ...$columns,
            ],
        ]);
        return [
            self::ACCOUNTS => $table(1, 'Bankovní účty', [
                ['id' => 'account_number', 'name' => 'Číslo účtu', 'type' => 'varchar', 'length' => 40],
                ['id' => 'currency', 'name' => 'Měna účtu', 'formLabel' => 'Měna', 'type' => 'varchar', 'length' => 3],
            ]),
            self::ADDRESSES => $table(2, 'Adresy', [
                ['id' => 'city', 'name' => 'Obec', 'type' => 'varchar', 'length' => 80],
            ]),
        ];
    }

    private static function item(AreaDiffGroup $group, ?string $key = '18', array $values = [], string $label = '⏱ Banka'): AreaDiffItem
    {
        return new AreaDiffItem($group, '17', $label, entryId: 1, key: $key, values: $values);
    }

    private static function child(AreaDiffGroup $group, array $values = []): AreaDiffItem
    {
        return new AreaDiffItem($group, '17', '⏱ Banka', entryId: 1, key: '18', values: $values, childTable: self::ADDRESSES, childKey: '17-A1');
    }

    public function testItemIsNamedByItsLabelAndSourceKey(): void
    {
        // Klíč v cíli jen tam, kde se od klíče zdroje liší.
        $this->assertSame('“⏱ Banka” (source 17, target key 18)', ConvertTelling::itemName(null, self::item(AreaDiffGroup::Create)));
        $this->assertSame('“⏱ Banka” (source 17)', ConvertTelling::itemName(null, self::item(AreaDiffGroup::Create, '17')));
        $this->assertSame('“⏱ Banka” (source 17)', ConvertTelling::itemName(null, self::item(AreaDiffGroup::Create, null)));
        $this->assertSame('“⏱ Banka” (source 17)', ConvertTelling::itemName(null, self::item(AreaDiffGroup::Create), targetKey: false));
        // Položka bez popisku se jmenuje klíčem zdroje.
        $this->assertSame('“17” (source 17, target key 18)', ConvertTelling::itemName(null, self::item(AreaDiffGroup::Create, label: '')));

        $cs = $this->czech();
        $this->assertSame('„⏱ Banka“ (zdroj 17, klíč v cíli 18)', ConvertTelling::itemName($cs, self::item(AreaDiffGroup::Create)));
        $this->assertSame('„⏱ Banka“ (zdroj 17)', ConvertTelling::itemName($cs, self::item(AreaDiffGroup::Create, '17')));
        // Popisek od konektoru se nečte jako parametr textu.
        $this->assertSame('„{key}“ (zdroj 17, klíč v cíli 18)', ConvertTelling::itemName($cs, self::item(AreaDiffGroup::Create, label: '{key}')));
    }

    public function testFailedWriteNamesTheItem(): void
    {
        $cs = $this->czech();
        $name = '„⏱ Banka“ (zdroj 17, klíč v cíli 18)';

        $this->assertSame("Položka {$name} nejde založit: proč", ConvertTelling::writeFailed($cs, self::item(AreaDiffGroup::Create), 'proč'));
        $this->assertSame("Položka {$name} nejde aktualizovat: proč", ConvertTelling::writeFailed($cs, self::item(AreaDiffGroup::Update), 'proč'));
        $this->assertSame("Položka {$name} nejde archivovat: proč", ConvertTelling::writeFailed($cs, self::item(AreaDiffGroup::Archive), 'proč'));
        $this->assertSame("Položka {$name} nejde obnovit: proč", ConvertTelling::writeFailed($cs, self::item(AreaDiffGroup::Restore), 'proč'));
        $this->assertSame(
            'Položka „⏱ Banka“ (zdroj 17) nejde založit: proč',
            ConvertTelling::writeFailed($cs, self::item(AreaDiffGroup::Create, '17'), 'proč'),
        );

        // Závislý řádek: jeho klíč a nadřazená položka — bez klíče v cíli.
        $this->assertSame(
            'Závislý záznam 17-A1 položky „⏱ Banka“ (zdroj 17) nejde založit: proč',
            ConvertTelling::writeFailed($cs, self::child(AreaDiffGroup::ChildCreate), 'proč'),
        );
        $this->assertSame(
            'Závislý záznam 17-A1 položky „⏱ Banka“ (zdroj 17) nejde aktualizovat: proč',
            ConvertTelling::writeFailed($cs, self::child(AreaDiffGroup::ChildUpdate), 'proč'),
        );

        // Bez zkompilované konfigurace anglicky.
        $this->assertSame(
            'The entry “⏱ Banka” (source 17, target key 18) cannot be created: why',
            ConvertTelling::writeFailed(null, self::item(AreaDiffGroup::Create), 'why'),
        );
        $this->assertSame(
            'The dependent record 17-A1 of the entry “⏱ Banka” (source 17) cannot be updated: why',
            ConvertTelling::writeFailed(null, self::child(AreaDiffGroup::ChildUpdate), 'why'),
        );
    }

    public function testUnsettledRowNamesTheItemAndItsColumns(): void
    {
        $cs = $this->czech();
        $tables = self::tables();
        $tail = ' — konektor má dodat hodnoty ve tvaru, v jakém je zdroj dat ukládá.';

        $this->assertSame(
            'Položka „⏱ Banka“ (zdroj 17, klíč v cíli 18) se po převodu od zdroje stále liší (Číslo účtu, Měna)' . $tail,
            ConvertTelling::unsettled($cs, self::item(AreaDiffGroup::Update, values: ['account_number' => '1', 'currency' => 'CZK']), $tables, self::ACCOUNTS),
        );
        // Bez měněných sloupců (archivace) říká skupinu plánu.
        $this->assertSame(
            'Položka „⏱ Banka“ (zdroj 17) se po převodu od zdroje stále liší (archive)' . $tail,
            ConvertTelling::unsettled($cs, self::item(AreaDiffGroup::Archive, '17'), $tables, self::ACCOUNTS),
        );
        // Závislý řádek bere názvy sloupců ze své tabulky.
        $this->assertSame(
            'Závislý záznam 17-A1 položky „⏱ Banka“ (zdroj 17) se po převodu od zdroje stále liší (Obec)' . $tail,
            ConvertTelling::unsettled($cs, self::child(AreaDiffGroup::ChildUpdate, ['city' => 'Zlín']), $tables, self::ACCOUNTS),
        );
        $this->assertSame(
            'The entry “⏱ Banka” (source 17, target key 18) still differs from the source after the conversion (Měna) — the connector has to give the values in the form the data source stores.',
            ConvertTelling::unsettled(null, self::item(AreaDiffGroup::Update, values: ['currency' => 'CZK']), $tables, self::ACCOUNTS),
        );
    }

    public function testProblemsNameTheColumn(): void
    {
        $tables = self::tables();

        $this->assertSame(
            'Číslo účtu: Musí být vyplněn alespoň jeden z údajů.; Měna: Neznámá měna.',
            ConvertTelling::problems([
                new ValidationError('account_number', 'Musí být vyplněn alespoň jeden z údajů.'),
                new ValidationError('currency', 'Neznámá měna.'),
            ], $tables, self::ACCOUNTS),
        );
        // Chyba bez sloupce jde jen hláškou.
        $this->assertSame(
            'Účet už existuje.; Bez sloupce.',
            ConvertTelling::problems([
                new ValidationError(ValidationError::FIELD_FORM, 'Účet už existuje.'),
                new ValidationError('', 'Bez sloupce.'),
            ], $tables, self::ACCOUNTS),
        );
        // Sloupec, který definice tabulky nezná, zůstává svým id.
        $this->assertSame(
            'rows.0.unit_price: Chybí cena.; _virtual: Chybí.',
            ConvertTelling::problems([
                new ValidationError('rows.0.unit_price', 'Chybí cena.'),
                new ValidationError('_virtual', 'Chybí.'),
            ], $tables, self::ACCOUNTS),
        );
        $this->assertSame('city: Chybí.', ConvertTelling::problems([new ValidationError('city', 'Chybí.')], $tables, 'unknown_table'));
        $this->assertSame('', ConvertTelling::problems([], $tables, self::ACCOUNTS));
    }

    /** Cíl neexistuje (#195 D151): věta jmenuje cíl, ne položku — ta stojí v plánu vedle ní. */
    public function testMissingTargetNamesTheTargetNotTheItem(): void
    {
        $cs = $this->czech();
        $item = self::item(AreaDiffGroup::TargetMissing, '18');
        $this->assertSame(
            'Cíl @18 v cílové tabulce není (nebo jeho klíč drží dva záznamy) — rozhodni položku znovu.',
            ConvertTelling::targetMissing($cs, $item),
        );
        $this->assertSame('Položka nemá platný cíl — rozhodni ji znovu.', ConvertTelling::targetMissing($cs, self::item(AreaDiffGroup::TargetMissing, null)));
        $this->assertSame(
            'The target @18 is not in the target table (or two records hold its key) — decide the entry again.',
            ConvertTelling::targetMissing(null, $item),
        );
        $finding = new AreaConvertFinding(AreaConvertFinding::TARGET_MISSING, '17', '⏱ Banka', ConvertTelling::targetMissing(null, $item));
        $this->assertSame('17: ' . $finding->message, ConvertTelling::findingLine($finding));
    }

    /**
     * Nevyřešený odkaz (#225 D19): důvod jmenuje popisek odkazované hodnoty
     * místo klíče a text řekne i druhou cestu — rozhodnout jinak tu
     * hodnotu; je-li její oblast hotová, nejdřív ji odemknout.
     */
    public function testUnresolvedReferenceNamesTheValueAndSaysBothWays(): void
    {
        $cs = $this->czech();
        $plan = ConversionPlan::fromArray(['steps' => [['id' => 'items', 'name' => 'Položky', 'areas' => [
            ['id' => 'units', 'name' => 'Jednotky', 'table' => self::ADDRESSES],
            ['id' => 'items', 'name' => 'Položky', 'table' => self::ACCOUNTS, 'references' => ['units']],
        ]]]]);
        $item = static fn (string $reason, ?string $label, array $reference = ['map' => 'units', 'key' => 'str']): AreaDiffItem => new AreaDiffItem(
            AreaDiffGroup::Unresolved,
            '17',
            'Kopie A4',
            entryId: 1,
            unresolved: [new UnresolvedReference('currency', ValueReference::parse($reference), $reason, self::ADDRESSES, area: 'units', label: $label)],
        );
        $tables = self::tables();

        $skipped = $item(UnresolvedReference::NOT_CONVERTED, 'Stránka');
        $this->assertSame('Měna: Stránka se podle mapy Jednotky nepřevádí', ConvertTelling::unresolvedProblems($cs, $skipped, $plan, $tables, self::ACCOUNTS));
        // Bez stavu plánu (souhrn akce Převést) jen důvod.
        $this->assertSame('Záznam nejde zapsat — Měna: Stránka se podle mapy Jednotky nepřevádí.', ConvertTelling::unresolved($cs, $skipped, $plan, $tables, self::ACCOUNTS));
        // V plánu převodu oblasti i cesta ven.
        $this->assertSame(
            'Záznam nejde zapsat — Měna: Stránka se podle mapy Jednotky nepřevádí. Rozhodni jinak tuhle položku, nebo v oblasti Jednotky rozhodni jinak hodnotu Stránka.',
            ConvertTelling::unresolved($cs, $skipped, $plan, $tables, self::ACCOUNTS, []),
        );
        $this->assertStringEndsWith(
            'nebo v oblasti Jednotky rozhodni jinak hodnotu Stránka — ta oblast je hotová, nejdřív ji odemkni.',
            ConvertTelling::unresolved($cs, $skipped, $plan, $tables, self::ACCOUNTS, ['units']),
        );
        // Hodnota bez popisku se jmenuje klíčem; čeká-li na rozhodnutí, cesta je táž.
        $waiting = $item(UnresolvedReference::UNDECIDED, null);
        $this->assertSame(
            'Záznam nejde zapsat — Měna: str je v mapě Jednotky k rozhodnutí. Rozhodni jinak tuhle položku, nebo v oblasti Jednotky rozhodni jinak hodnotu str.',
            ConvertTelling::unresolved($cs, $waiting, $plan, $tables, self::ACCOUNTS, []),
        );
        // Jiné důvody druhou cestu nemají: oblast stačí převést, nebo hodnota ve snímku není.
        foreach ([UnresolvedReference::NOT_CREATED, UnresolvedReference::NOT_IN_SNAPSHOT, UnresolvedReference::MISSING, UnresolvedReference::TARGET_MISSING] as $reason) {
            $this->assertNull(ConvertTelling::unresolvedWay($cs, $item($reason, 'Stránka'), $plan, []), $reason);
        }
        $this->assertNull(ConvertTelling::unresolvedWay($cs, $item(UnresolvedReference::NOT_FOUND, null, ['ref' => '@ks']), $plan, []));
        // Anglický fallback bez katalogu.
        $this->assertSame(
            'The record cannot be written — Měna: Stránka is not converted according to the map Jednotky. Decide this entry another way, or decide Stránka another way in the area Jednotky.',
            ConvertTelling::unresolved(null, $skipped, $plan, $tables, self::ACCOUNTS, []),
        );
    }

    public function testListingDoesNotRepeatTheSourceKey(): void
    {
        $item = self::item(AreaDiffGroup::Create);
        $failed = new AreaConvertFinding(AreaConvertFinding::FAILED, '17', '⏱ Banka', ConvertTelling::writeFailed(null, $item, 'why'));
        $unsettled = new AreaConvertFinding(AreaConvertFinding::UNSETTLED, '17', '⏱ Banka', ConvertTelling::unsettled(null, $item, [], ''));
        // Nález plánu položku ve zprávě nenese — klíč zdroje před ním zůstává.
        $conflict = new AreaConvertFinding(AreaConvertFinding::CONFLICT, '19', 'Spořicí', ConvertTelling::conflict(null, self::item(AreaDiffGroup::Conflict, '20')));

        $this->assertSame([true, true, false], [$failed->namesItem(), $unsettled->namesItem(), $conflict->namesItem()]);
        foreach ([AreaConvertFinding::BLOCKED, AreaConvertFinding::CHILD_GONE, AreaConvertFinding::UNRESOLVED, AreaConvertFinding::TARGET_MISSING] as $kind) {
            $this->assertFalse((new AreaConvertFinding($kind, 'K', 'L', 'm'))->namesItem(), $kind);
        }

        $this->assertSame($failed->message, ConvertTelling::findingLine($failed));
        $this->assertSame($unsettled->message, ConvertTelling::findingLine($unsettled));
        $this->assertSame('19: ' . $conflict->message, ConvertTelling::findingLine($conflict));

        // Zpráva akce: klíč zdroje je u selhaného zápisu jednou.
        $area = new PlanArea('bankAccounts', 'Bank accounts', self::ACCOUNTS, 'codebooks');
        $result = new AreaConvertResult($area, counts: [AreaDiffGroup::Create->value => 1], findings: [$failed, $conflict]);
        $told = ConvertTelling::result(null, $result);
        $this->assertSame(
            'Bank accounts: nothing was written, the conversion failed. Problems: 2. '
                . 'The entry “⏱ Banka” (source 17, target key 18) cannot be created: why | '
                . '19: The key 20 is already held by another record of the data source, or another entry of the map creates it. The action Resolve the conflict at the entry offers what to do.',
            $told,
        );
        $this->assertSame(1, substr_count($told, '17'));
    }
}
