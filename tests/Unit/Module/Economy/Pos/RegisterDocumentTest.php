<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\RegisterDocument;

/**
 * Kasa (#222 U3, U4, U12): pokladna živá a v domácí měně, aspoň jedna
 * úhrada, karta jen s výchozím terminálem pokladny V pořádku a s osobou
 * pro saldokonto, název jedinečný mezi nesmazanými.
 */
class RegisterDocumentTest extends TestCase
{
    use PosTestSupport;

    private const array VALID = ['name' => 'Bar', 'cash_desk' => 3, 'pay_cash' => 1, 'pay_card' => 0, 'receipt_print' => 'onRequest'];

    /**
     * @param array<string, mixed>|null $stored uložený řádek kasy
     * @param array<int, array{currency: string, docState: int}> $cashDesks
     * @param array<int, array{partner: ?int}> $terminals pokladna → výchozí terminál V pořádku
     * @param list<string> $names názvy jiných kas mimo koš
     */
    private function doc(?array $stored = null, ?array $cashDesks = null, array $terminals = [], array $names = []): RegisterDocument
    {
        $doc = new class extends RegisterDocument {
            public ?array $stored = null;
            public array $cashDesks = [];
            public array $terminals = [];
            public array $names = [];
            public int $terminalQueries = 0;

            protected function homeCurrency(): string
            {
                return 'czk';
            }

            protected function loadRegisterRow(int $id): ?array
            {
                return $this->stored;
            }

            protected function countRegistersNamed(string $name, ?int $exceptId): int
            {
                return count(array_filter($this->names, static fn(string $n): bool => mb_strtolower($n) === mb_strtolower($name)));
            }

            protected function loadCashDesk(int $id): ?array
            {
                return isset($this->cashDesks[$id]) ? ['id' => $id] + $this->cashDesks[$id] : null;
            }

            protected function defaultTerminal(int $cashDeskId): ?array
            {
                $this->terminalQueries++;
                return isset($this->terminals[$cashDeskId])
                    ? ['id' => 9, 'kind' => 0, 'cash_desk' => $cashDeskId] + $this->terminals[$cashDeskId]
                    : null;
            }

            /** @return array{old: int, new: int}|null */
            public function transitionAfterSave(array $data, ?array $original): ?array
            {
                $this->beforeSave($data, $original);
                return $this->stateTransition;
            }

            public function saved(array $data, ?array $original = null): array
            {
                $this->beforeSave($data, $original);
                return $data;
            }
        };
        $doc->stored = $stored;
        $doc->cashDesks = $cashDesks ?? [
            3 => ['currency' => 'czk', 'docState' => 40],
            4 => ['currency' => 'eur', 'docState' => 40],
            5 => ['currency' => 'czk', 'docState' => 70],
            6 => ['currency' => 'CZK', 'docState' => 10],
        ];
        $doc->terminals = $terminals;
        $doc->names = $names;
        $doc->setConfig($this->posConfig());
        return $doc;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function codes(RegisterDocument $doc, array $data): array
    {
        return array_map(
            static fn(array $e): string => $e['column'] . ':' . $e['code'],
            $doc->validate($data)->toArray(),
        );
    }

    public function testValidRegisterPasses(): void
    {
        $this->assertSame([], $this->codes($this->doc(), self::VALID));
        $this->assertSame([], $this->codes($this->doc(), ['cash_desk' => 6] + self::VALID), 'pokladna v Konceptu žije, měna bez ohledu na velikost písmen');
    }

    public function testNameIsRequiredAndUniqueAmongRegistersOutsideTrash(): void
    {
        $this->assertSame(['name:required'], $this->codes($this->doc(), ['name' => '  '] + self::VALID));
        $this->assertSame(['name:duplicate'], $this->codes($this->doc(names: ['bar']), self::VALID));
        $this->assertSame([], $this->codes($this->doc(names: ['Bar 2']), self::VALID));
    }

    public function testCashDeskMustExistLiveAndBeInTheHomeCurrency(): void
    {
        $doc = $this->doc();

        $this->assertSame(['cash_desk:required'], $this->codes($doc, ['cash_desk' => null] + self::VALID));
        $this->assertSame(['cash_desk:invalid'], $this->codes($doc, ['cash_desk' => 99] + self::VALID));
        $this->assertSame(['cash_desk:cash_desk_currency'], $this->codes($doc, ['cash_desk' => 4] + self::VALID));
        $this->assertSame(['cash_desk:cash_desk_not_live'], $this->codes($doc, ['cash_desk' => 5] + self::VALID));
    }

    public function testAtLeastOnePaymentIsOn(): void
    {
        $this->assertSame(['pay_cash:no_payment'], $this->codes($this->doc(), ['pay_cash' => 0, 'pay_card' => 0] + self::VALID));
        $this->assertSame([], $this->codes($this->doc(), ['pay_cash' => 0, 'pay_card' => 1] + self::VALID));
    }

    public function testCardNeedsTheDefaultTerminalOnlyWhenConfirming(): void
    {
        $card = ['pay_card' => 1] + self::VALID;

        // Koncept a V opravě terminál nehlídají.
        $draft = $this->doc();
        $this->assertSame([], $this->codes($draft, $card));
        $this->assertSame([], $this->codes($draft, ['docState' => 80] + $card));
        $this->assertSame(0, $draft->terminalQueries);

        // Bez výchozího terminálu V pořádku (i terminál v Konceptu výběr nevrátí).
        $this->assertSame(['pay_card:card_terminal_missing'], $this->codes($this->doc(), ['docState' => 40] + $card));
        // Terminál bez osoby pro saldokonto.
        $this->assertSame(
            ['pay_card:card_terminal_partner'],
            $this->codes($this->doc(terminals: [3 => ['partner' => null]]), ['docState' => 40] + $card),
        );
        $this->assertSame([], $this->codes($this->doc(terminals: [3 => ['partner' => 12]]), ['docState' => 40] + $card));

        // Jen hotově: terminál se nehledá.
        $cash = $this->doc();
        $this->assertSame([], $this->codes($cash, ['docState' => 40] + self::VALID));
        $this->assertSame(0, $cash->terminalQueries);
    }

    public function testRulesAreEvaluatedOverTheStoredRow(): void
    {
        $stored = ['id' => 7, 'docState' => 80, 'pay_card' => 1] + self::VALID;

        // Potvrzení posílá jen stav — karta se bere z uloženého řádku.
        $this->assertSame(['pay_card:card_terminal_missing'], $this->codes($this->doc($stored), ['id' => 7, 'docState' => 40]));
        // Vypnutí hotovosti u kasy bez karty.
        $this->assertSame(
            ['pay_cash:no_payment'],
            $this->codes($this->doc(['id' => 7, 'docState' => 10] + self::VALID), ['id' => 7, 'pay_cash' => 0]),
        );
    }

    public function testArchiveAndTrashCheckNothingButTheName(): void
    {
        // Pokladna kasy mezitím zanikla, úhrada žádná — archivovat i smazat jde.
        $stored = ['id' => 7, 'docState' => 40, 'cash_desk' => 5, 'pay_cash' => 0, 'pay_card' => 0] + self::VALID;

        $this->assertSame([], $this->codes($this->doc($stored), ['id' => 7, 'docState' => 70]));
        $this->assertSame([], $this->codes($this->doc($stored, names: ['Bar']), ['id' => 7, 'docState' => 90]), 'koš nehlídá ani název');
        $this->assertSame(['name:duplicate'], $this->codes($this->doc($stored, names: ['Bar']), ['id' => 7, 'docState' => 70]));
    }

    public function testUnknownReceiptPrintModeIsRefused(): void
    {
        $this->assertSame(['receipt_print:invalid'], $this->codes($this->doc(), ['receipt_print' => 'never'] + self::VALID));
        $this->assertSame([], $this->codes($this->doc(), ['receipt_print' => 'always'] + self::VALID));
    }

    public function testUnknownReceiptWidthIsRefused(): void
    {
        $this->assertSame(['receipt_width:invalid'], $this->codes($this->doc(), ['receipt_width' => 72] + self::VALID));
        $this->assertSame([], $this->codes($this->doc(), ['receipt_width' => 58] + self::VALID));
        $this->assertSame([], $this->codes($this->doc(), ['receipt_width' => '80'] + self::VALID), 'formulář posílá i text');
        // Uložení bez sloupce (jen změněná pole) šířku nehlídá.
        $this->assertSame([], $this->codes($this->doc(), self::VALID));
    }

    public function testBeforeSaveTrimsAndTracksTheStateChange(): void
    {
        $doc = $this->doc();

        $saved = $doc->saved(['name' => '  Bar ', 'notice' => '  ']);
        $this->assertSame('Bar', $saved['name']);
        $this->assertNull($saved['notice']);

        $this->assertSame(['old' => 10, 'new' => 40], $doc->transitionAfterSave(['docState' => 40], ['docState' => 10]));
        $this->assertNull($doc->transitionAfterSave(['name' => 'Bar'], ['docState' => 40]));
    }
}
