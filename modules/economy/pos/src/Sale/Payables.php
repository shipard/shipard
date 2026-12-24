<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Docs\Core\PartnerBalanceResolver;
use Shipard\Module\Docs\Core\RoundingModes;
use Shipard\Module\Docs\Core\TotalRoundingAuto;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Částka k úhradě podle způsobu úhrady a to, jestli jde způsob použít
 * (#222 U30, U32).
 *
 * **Zaokrouhlení nepočítá prodejní obrazovka ani tahle třída sama** — mód
 * dává pravidlo dokladu ({@see TotalRoundingAuto::modeFor()}: způsob úhrady,
 * měna, země zdroje dat) a částku {@see RoundingModes::apply()}, tedy totéž,
 * co spočítá prodejka. Hotovost v korunách tak vyjde na celé koruny, karta
 * na haléře. Bez konfigurace způsobů úhrady (zdroj dat před `ds-upgrade`)
 * se nezaokrouhluje; skutečnou částku stejně potvrdí až prodejka a úhrada
 * s jinou částkou skončí konfliktem.
 *
 * **Karta** jde použít, jen když ji kasa přijímá a pokladna má výchozí
 * platební terminál V pořádku s osobou pro saldokonto — stejný výběr jako
 * u dokladu ({@see PartnerBalanceResolver::defaultCashDeskTerminal()}).
 * Kasa V opravě tuhle kontrolu při uložení nemá, proto ji prodej dělá
 * pokaždé znovu a důvod říká slovy.
 */
final class Payables
{
    public const string CASH = 'cash';
    public const string CARD = 'card';

    /** Způsob úhrady kasy → kód způsobu úhrady dokladu (`docs.core.paymentMethods`). */
    public const array METHOD_CODES = [self::CASH => 0, self::CARD => PartnerBalanceResolver::METHOD_CARD];

    /**
     * @param \Closure(int): (array{partner?: ?int}|null) $terminalOf výchozí terminál pokladny, null = žádný
     */
    public function __construct(
        private readonly ?ConfigRuntime $config,
        private readonly string $currency,
        private readonly ?string $country,
        private readonly Texts $texts,
        private readonly \Closure $terminalOf,
    ) {}

    public static function create(
        DataSourceConnection $db,
        ?ConfigRuntime $config,
        ?DataSourceConfig $dsConfig,
        string $currency,
        Texts $texts,
    ): self {
        $resolver = new PartnerBalanceResolver($db->getDibiConnection(), $config);

        return new self(
            $config,
            $currency,
            $dsConfig?->getCountry(),
            $texts,
            static fn (int $cashDesk): ?array => $resolver->defaultCashDeskTerminal($cashDesk),
        );
    }

    /**
     * Úhrady prodeje na kase: u každého způsobu, jestli jde použít, a částka
     * k úhradě. Karta, kterou kasa přijímá a která použít nejde, nese důvod.
     *
     * @param array<string, mixed> $register kasa ({@see Registers::sellable()})
     * @return array{cash: array{enabled: bool, amount: float}, card: array{enabled: bool, amount: float, reason: ?string}}
     */
    public function of(array $register, float $total): array
    {
        $cardReason = !empty($register['pay_card']) ? $this->cardRefusal($register) : null;

        return [
            self::CASH => [
                'enabled' => !empty($register['pay_cash']),
                'amount'  => $this->amount(self::CASH, $total),
            ],
            self::CARD => [
                'enabled' => !empty($register['pay_card']) && $cardReason === null,
                'amount'  => $this->amount(self::CARD, $total),
                'reason'  => $cardReason,
            ],
        ];
    }

    /** Částka k úhradě daným způsobem. */
    public function amount(string $method, float $total): float
    {
        $mode = TotalRoundingAuto::modeFor($this->config, self::METHOD_CODES[$method], $this->currency, $this->country);

        return RoundingModes::apply($total, $mode ?? RoundingModes::ON_CENT);
    }

    /**
     * Proč na kase nejde platit kartou, i když ji přijímá; null = jde.
     *
     * @param array<string, mixed> $register
     */
    public function cardRefusal(array $register): ?string
    {
        $terminal = ($this->terminalOf)((int) ($register['cash_desk'] ?? 0));
        if ($terminal === null) {
            return $this->texts->t(
                'pay.cardNoTerminal',
                'The cash desk of this register has no default payment terminal.',
            );
        }
        if (empty($terminal['partner'])) {
            return $this->texts->t(
                'pay.cardNoPartner',
                'The payment terminal of the cash desk has no person for the balance.',
            );
        }
        return null;
    }
}
