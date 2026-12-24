<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Sale;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Částky k úhradě (#222 U30, U32): hotovost se zaokrouhluje podle pravidel
 * dokladu pro měnu a zemi, karta na haléře; karta bez výchozího terminálu
 * s osobou pro saldokonto použít nejde a řekne proč.
 */
class PayablesTest extends TestCase
{
    use PosTestSupport;

    private const array REGISTER = ['id' => 1, 'cash_desk' => 4, 'pay_cash' => 1, 'pay_card' => 1];

    public function testCashInCrownsIsRoundedToWholeCrownsAndCardToHellers(): void
    {
        $payables = $this->payables();

        $this->assertSame([
            'cash' => ['enabled' => true, 'amount' => 46.0],
            'card' => ['enabled' => true, 'amount' => 45.5, 'reason' => null],
        ], $payables->of(self::REGISTER, 45.5));

        $this->assertSame(45.0, $payables->amount(Payables::CASH, 45.49));
        $this->assertSame(45.49, $payables->amount(Payables::CARD, 45.49));
        $this->assertSame(0.0, $payables->amount(Payables::CASH, 0.0));
    }

    public function testCashInEurosIsRoundedToFiveCentsWhereTheCountryDoesSo(): void
    {
        $slovakia = $this->payables(currency: 'EUR', country: 'sk');
        $this->assertSame(12.35, $slovakia->amount(Payables::CASH, 12.33));
        $this->assertSame(12.3, $slovakia->amount(Payables::CASH, 12.32));
        $this->assertSame(12.33, $slovakia->amount(Payables::CARD, 12.33));

        // Euro v zemi, která hotovost nezaokrouhluje, a koruny mimo Česko: na centy.
        $this->assertSame(12.33, $this->payables(currency: 'EUR', country: 'de')->amount(Payables::CASH, 12.33));
        $this->assertSame(45.5, $this->payables(currency: 'CZK', country: 'sk')->amount(Payables::CASH, 45.5));
    }

    public function testWithoutRoundingConfigurationNothingIsRounded(): void
    {
        // Zdroj dat před ds-upgrade nebo bez země: mód nejde určit, částka zůstává.
        $this->assertSame(45.5, $this->payables(rounding: false)->amount(Payables::CASH, 45.5));
        $this->assertSame(45.5, $this->payables(country: null)->amount(Payables::CASH, 45.5));
    }

    public function testMethodsFollowTheRegister(): void
    {
        $cashOnly = $this->payables()->of(['pay_card' => 0] + self::REGISTER, 10.0);
        $this->assertTrue($cashOnly['cash']['enabled']);
        $this->assertFalse($cashOnly['card']['enabled']);
        $this->assertNull($cashOnly['card']['reason'], 'kartu kasa nepřijímá — není co vysvětlovat');

        $cardOnly = $this->payables()->of(['pay_cash' => 0] + self::REGISTER, 10.0);
        $this->assertFalse($cardOnly['cash']['enabled']);
        $this->assertTrue($cardOnly['card']['enabled']);
    }

    public function testCardWithoutDefaultTerminalCannotBeUsed(): void
    {
        $card = $this->payables(terminal: null)->of(self::REGISTER, 10.0)['card'];

        $this->assertFalse($card['enabled']);
        $this->assertSame('Pokladna této kasy nemá výchozí platební terminál.', $card['reason']);
    }

    public function testCardWhoseTerminalHasNoBalancePersonCannotBeUsed(): void
    {
        $card = $this->payables(terminal: ['id' => 3, 'partner' => null])->of(self::REGISTER, 10.0)['card'];

        $this->assertFalse($card['enabled']);
        $this->assertSame('Platební terminál pokladny nemá osobu pro saldokonto.', $card['reason']);
    }

    public function testTerminalIsLookedUpForTheCashDeskOfTheRegister(): void
    {
        $asked = [];
        $config = $this->posConfig();
        $payables = new Payables($config, 'CZK', 'cz', \Shipard\Module\Economy\Pos\Texts::of($config), static function (int $cashDesk) use (&$asked): ?array {
            $asked[] = $cashDesk;
            return ['id' => 3, 'partner' => 8];
        });

        $payables->of(self::REGISTER, 10.0);
        $payables->of(['pay_card' => 0] + self::REGISTER, 10.0);

        $this->assertSame([4], $asked, 'kasa bez karty se na terminál neptá');
    }
}
