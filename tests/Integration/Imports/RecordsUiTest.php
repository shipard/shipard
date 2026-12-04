<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\Request;
use Shipard\Api\ViewerLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Page\PageContract;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Ui\ConversionPage;

/**
 * Oblast záznamů v aplikaci (#185 D117–D119, task import-records U8, U9):
 * stránka Převod dat vede přes Zkontrolovat a Převést k nálezům, ukazuje
 * průběh běžící úlohy a skupiny dokladů; viewer Doklady převodu a detail
 * oblasti ukazují výsledky po záznamech.
 */
class RecordsUiTest extends RecordsTestCase
{
    use ConversionPageHarness;

    private const STEP = 'documents';

    /** @return array<string, mixed> položka oblasti dokladů v těle karty kroku */
    private function documentsItem(?JobLog $jobs = null): array
    {
        $body = $this->conversionPage($jobs, null, $this->fills())->cardBody($this->pageContext(), self::STEP);
        $this->assertNotNull($body);
        return array_column(PageContract::cardBody($body)['items'], null, 'id')[self::AREA_DOCUMENTS];
    }

    /** @return array<string, mixed> hláška „Další krok“ */
    private function nextStep(?JobLog $jobs = null): array
    {
        return $this->pageNextStep($jobs, null, $this->fills());
    }

    /**
     * @param array<string, mixed> $item
     * @return list<array<string, mixed>> bloky náhledu oblasti
     */
    private static function preview(array $item): array
    {
        return $item['content']['blocks'] ?? [];
    }

    public function testPageLeadsThroughCheckAndConvertToTheFindings(): void
    {
        $this->prepareDocuments();

        // Nic není zkontrolováno: rada i hlavní tlačítko oblasti je Zkontrolovat.
        $next = $this->nextStep();
        $this->assertSame(['info', 'Další krok: Doklady — zkontrolovat doklady'], [$next['tone'], $next['title']]);
        $item = $this->documentsItem();
        $this->assertSame(AreaAdvice::ACTION_CHECK_RECORDS, $item['action']['id']);
        $this->assertSame('Ze zdroje · V období: 7 • převedeno: 0 • k převodu: 7 • nálezy: 0', $item['meta']);
        $preview = self::preview($item);
        $this->assertStringEndsWith('Zatím nezkontrolováno.', $preview[0]['text']);
        // Skupiny dokladů zdroje a pod nimi ty, které se nepřevádějí, s důvodem.
        $this->assertSame(['Skupina', 'V období', 'Převedeno', 'Nálezy'], array_column($preview[1]['columns'], 'label'));
        $this->assertSame(
            ['Faktury přijaté' => '1', 'Faktury vydané' => '5', 'Účetní doklady' => '1'],
            array_column($preview[1]['rows'], 'total', 'group'),
        );
        $this->assertSame(['type' => 'heading', 'text' => 'Nepřevádí se'], $preview[2]);
        $this->assertCount(2, $preview[3]['rows']);
        $this->assertNotSame('', $preview[3]['rows'][0]['reason']);

        // Po kontrole: co Převést založí a co má nález, je znát bez zápisu.
        $this->runRecords(check: true);
        $next = $this->nextStep();
        $this->assertSame('Další krok: Doklady — převést doklady', $next['title']);
        $this->assertStringStartsWith('Záznamy zdroje čekají na převod (4).', $next['text']);
        $item = $this->documentsItem();
        $this->assertSame([AreaAdvice::ACTION_CONVERT, 'primary'], [$item['action']['id'], $item['action']['variant']]);
        $this->assertSame('Ze zdroje · V období: 7 • převedeno: 0 • k převodu: 4 • nálezy: 2', $item['meta']);
        $this->assertContains('recordFindings', array_column($item['actions'], 'id'));
        $this->assertStringEndsWith('Převést založí 4 doklady; s nálezem: 2.', self::preview($item)[0]['text']);

        // Po převodu zbývají jen nálezy — hlavní tlačítko je ukáže.
        $this->runRecords();
        $next = $this->nextStep();
        $this->assertSame(['warning', 'Další krok: Doklady — vyřešit nálezy dokladů (2)'], [$next['tone'], $next['title']]);
        $item = $this->documentsItem();
        $this->assertSame(['recordFindings', 'open_viewer', 'Nálezy (2)'], [$item['action']['id'], $item['action']['kind'], $item['action']['label']]);
        $this->assertSame(
            ['viewerId' => 'imports.core.records', 'filters' => ['area' => self::AREA_DOCUMENTS, 'finding' => '1']],
            $item['action']['target'],
        );
        $this->assertStringStartsWith('Ze zdroje · V období: 7 • převedeno: 4 • k převodu: 0 • nálezy: 2', $item['meta']);
        $preview = self::preview($item);
        $this->assertStringContainsString('z toho ze zdroje: 4.', $preview[0]['text']);
        $this->assertSame(['Skupina', 'V období', 'Převedeno', 'Nepřevádí se', 'Nálezy'], array_column($preview[1]['columns'], 'label'));
        $fv = array_column($preview[1]['rows'], null, 'group')['Faktury vydané'];
        $this->assertSame(['5', '2', '1', '2'], [$fv['total'], $fv['converted'], $fv['skipped'], $fv['findings']]);
        $this->assertStringStartsWith('poslední kontrola ', end($preview)['text']);
    }

    public function testRunningJobOfTheAreaShowsItsProgressInsteadOfTheAction(): void
    {
        $this->prepareDocuments();
        $jobs = new JobLog($this->db, static fn (string $code): bool => false, static fn (): \DateTimeImmutable => new \DateTimeImmutable('now'));
        $job = $jobs->start(Job::KIND_RECORDS, $this->sourceId(), Job::MODE_CONVERT, Job::ORIGIN_CLI, osUser: 'jana', taken: true, area: self::AREA_DOCUMENTS);

        $page = $this->buildPage($jobs, null, true, $this->fills());
        $this->assertSame(ConversionPage::REFRESH_SECONDS, $page['refreshSeconds']);
        $this->assertSame('Běží úloha: Převod záznamů', $page['notices'][0]['title']);
        $item = $this->documentsItem($jobs);
        $this->assertEmpty($item['action'] ?? null);
        $this->assertStringStartsWith('Převod dokladů… · Ze zdroje', $item['meta']);

        $jobs->phase($job->id, Job::PHASE_RECORDS);
        $jobs->progress($job->id, 3, 7, true);
        $this->assertStringContainsString('(fáze: převod dokladů, 3 z 7)', $this->nextStep($jobs)['text']);
        $this->assertStringStartsWith('Převod dokladů: 3 / 7 · Ze zdroje', $this->documentsItem($jobs)['meta']);

        // Po doběhnutí úlohy je akce oblasti zpět.
        $jobs->finish($job->id, Job::STATE_DONE);
        $this->assertSame(AreaAdvice::ACTION_CHECK_RECORDS, $this->documentsItem($jobs)['action']['id']);
    }

    public function testViewerShowsTheResultsAndTheAreaDetailGroupsTheFindings(): void
    {
        $this->prepareDocuments();
        $this->runRecords();

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $controller = new ViewerController();
        $admin = new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
        $config = $this->pageConfig();
        $rows = function (array $filter, AuthContext $auth, string $layout = 'grid') use ($controller, $registry, $config): array {
            $request = Request::fromArray('GET', '/_ui/viewer/imports.core.records/rows', ['layout' => $layout, 'filter' => $filter], '', []);
            return $controller->rows('imports.core.records', $request, $auth, $registry, $this->tables, $this->db, $config, 'cs')->getPayload();
        };
        $detail = fn (string $viewer, int $id): array => $controller->detail($viewer, $id, $admin, $registry, $this->tables, $this->db, $config, 'cs',
            DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig)->getPayload()['data'];
        $area = ['area' => self::AREA_DOCUMENTS];

        // Výsledky jsou jen pro správce.
        $this->assertSame('FORBIDDEN_ADMIN_ONLY', $rows($area, new AuthContext(true, 2, 'session', 'shpd_st_test', isAdmin: false))['error']['code']);

        $results = $this->results();
        $ids = static fn (array $payload): array => array_map(static fn (array $row): int => (int) $row['id'], $payload['data']['rows']);
        $of = static fn (string ...$keys): array => array_map(static fn (string $key): int => (int) $results[$key]['id'], $keys);

        $this->assertEqualsCanonicalizing($of('R1', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7'), $ids($rows($area, $admin)));
        // Filtr nálezů — kam vede tlačítko Nálezy — a filtr stavu a skupiny.
        $findings = $rows($area + ['finding' => '1'], $admin);
        $this->assertEqualsCanonicalizing($of('R4', 'R5'), $ids($findings));
        $this->assertEqualsCanonicalizing($of('R3'), $ids($rows($area + ['state' => 'skipped'], $admin)));
        $this->assertEqualsCanonicalizing($of('R6'), $ids($rows($area + ['group' => 'FP'], $admin)));
        $cells = array_column($findings['data']['rows'], 'cells', 'id')[(int) $results['R5']['id']];
        $this->assertSame('Nevyřešený odkaz', $cells['state']['text']);
        $this->assertNotSame('', (string) (is_array($cells['finding']) ? ($cells['finding']['text'] ?? '') : $cells['finding']));

        // Detail převedeného záznamu vede na doklad ve zdroji dat.
        $converted = $detail('imports.core.records', (int) $results['R1']['id'])['detail'];
        $open = array_column($converted['actions'] ?? [], null, 'kind')['open_detail'] ?? null;
        $this->assertSame(['viewerId' => 'docs.core.heads', 'recordId' => (int) $this->heads()['R1']['id']], $open['target'] ?? null);
        // Detail záznamu s nálezem říká, kde se nález řeší.
        $unresolved = (string) json_encode($detail('imports.core.records', (int) $results['R5']['id']), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Odkaz záznamu nejde vyřešit — rozhodni položku v mapě odkazované oblasti', $unresolved);
        $this->assertStringNotContainsString('open_detail', $unresolved);

        // Detail oblasti: skupiny v plánu, nálezy seskupené podle stavu, skupiny a kódu.
        $areaDetail = $detail('imports.core.areas', (int) $this->area(self::AREA_DOCUMENTS)['id'])['detail'];
        $this->assertContains('findings', array_column($areaDetail['tabs'], 'id'));
        $this->assertContains('recordFindings', array_column($areaDetail['actions'] ?? [], 'id'));
        $this->assertContains('imports.core.checkRecords', array_column($areaDetail['actions'] ?? [], 'id'));
        $json = (string) json_encode($areaDetail, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Záznamů s nálezem: 2.', $json);
        $this->assertStringContainsString('"label":"Poslední převedený záznam"', $json);
        $tab = array_column($areaDetail['tabs'], null, 'id')['findings'];
        $this->assertSame('composite', $tab['content']['type']);
        $table = array_values(array_filter($tab['content']['blocks'], static fn (array $block): bool => $block['type'] === 'table'))[0] ?? null;
        $this->assertNotNull($table);
        $this->assertSame(['Stav', 'Skupina', 'Kód', 'Záznamů', 'Příklad'], array_column($table['columns'], 'label'));
        $this->assertSame(
            [['Blokováno', 'Faktury vydané', '1'], ['Nevyřešený odkaz', 'Faktury vydané', '1']],
            array_map(static fn (array $row): array => [$row['state'], $row['group'], $row['count']], $table['rows']),
        );
    }
}
