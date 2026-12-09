<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\AccountingRulesViewer;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/** Pravidla účtování v Nastavení (#197 U16): spodní taby podle třídy syntetiky, řádek s větou. */
class AccountingRulesViewerTest extends TestCase
{
    public function testBottomTabsSplitBySyntheticClass(): void
    {
        $this->assertSame(['LEFT(r.`synthetic`, 1) IN %in', [['3']]], AccountingRulesViewer::tabCondition(AccountingRulesViewer::TAB_BALANCE));
        $this->assertSame(['LEFT(r.`synthetic`, 1) IN %in', [['5', '6']]], AccountingRulesViewer::tabCondition(AccountingRulesViewer::TAB_RESULT));
        $this->assertSame(['LEFT(r.`synthetic`, 1) NOT IN %in', [['3', '5', '6']]], AccountingRulesViewer::tabCondition(AccountingRulesViewer::TAB_OTHER));
        $this->assertSame(AccountingRulesViewer::tabCondition(AccountingRulesViewer::TAB_OTHER), AccountingRulesViewer::tabCondition('nope'));

        $viewer = new AccountingRulesViewer($this->createMock(DataSourceConnection::class), 'economy_accounting_rules');
        $this->assertSame(
            [AccountingRulesViewer::TAB_BALANCE, AccountingRulesViewer::TAB_RESULT, AccountingRulesViewer::TAB_OTHER],
            array_column($viewer->getBottomTabs(), 'id'),
        );
    }

    public function testRowIsSentenceWithValidityAndState(): void
    {
        $viewer = new AccountingRulesViewer($this->createMock(DataSourceConnection::class), 'economy_accounting_rules');
        $viewer->setConfig(ConfigRuntimeFactory::fromItems([ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM => []]));

        $row = $viewer->renderRow([
            'id' => 4, '_sentence' => 'Instead of 602 → 602006, when item kind = Ubytování',
            'valid_from' => '2026-01-01', 'valid_to' => null, 'note' => 'ubytovací služby', 'docState' => 40,
        ]);
        $this->assertSame(4, $row['id']);
        $this->assertSame('Instead of 602 → 602006, when item kind = Ubytování', $row['t1']);
        $this->assertNull($row['t2'], 'platnost nese věta, V pořádku štítek nemá');
        $this->assertSame('ubytovací služby', $row['t3']);

        $plain = $viewer->renderRow(['id' => 5, '_sentence' => 'x', 'docState' => 40]);
        $this->assertArrayNotHasKey('t3', $plain);
    }
}
