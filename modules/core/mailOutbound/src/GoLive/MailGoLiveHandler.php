<?php

declare(strict_types=1);

namespace Shipard\Module\Core\MailOutbound\GoLive;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\MailServiceFactory;

/**
 * Fronta odchozí pošty při přechodu do ostrého provozu (`goLiveHandlers`,
 * #56 D13, U12, U14, U15).
 *
 * Pojistka pošty se uplatní až při odesílání, ne při zařazení — zpráva, která
 * ve frontě přečká konec režimu převodu, by odešla skutečnému příjemci.
 *
 *  - **z převodu:** {@see finishPrevious()} vyřídí celou frontu, dokud ještě
 *    platí pojistka převodu ({@see MailOutboxService::settleQueue()}): výchozí
 *    pojistka zprávy zahodí, vlastní sekce zdroje dat je přesměruje. Co se
 *    vyřídit nepodaří, je blok — přechod skončí před změnou režimu. Pod
 *    pojistkou `drop` se vyřídí každá zpráva (nesestavuje se), takže
 *    z bloku vždy vede cesta: `shpd-ds ds-mail-safety set drop`;
 *  - **ze zkušebního režimu** fronta zůstává (zkušební režim poštu
 *    nezadržuje) a po přechodu odejde; `check()` řekne kolik. S `--empty`
 *    zmizí s daty.
 */
class MailGoLiveHandler implements GoLiveHandler
{
    public const string TEXTS_CFG_ITEM = 'core.mailOutbound.texts';

    private const array WAITING = ['pending', 'sending'];
    /** Z převodu se vyřizují i selhané zprávy — `mail-outbox-retry` by je po přechodu poslal ven. */
    private const array WAITING_IN_CONVERSION = ['pending', 'sending', 'failed'];

    public function check(GoLiveContext $context): array
    {
        $conversion = $context->fromConversion();
        $count = $this->count($context, $conversion ? self::WAITING_IN_CONVERSION : self::WAITING);
        if ($count === 0) {
            return [];
        }

        if ($context->empty) {
            return [GoLiveFinding::info($this->text(
                $context,
                'goLive.emptyQueue',
                'Outbound messages waiting in the queue: {count}. They are deleted with the data.',
                ['count' => $count],
            ), $count)];
        }
        if ($conversion) {
            return [GoLiveFinding::info($this->text(
                $context,
                'goLive.conversionQueue',
                'Outbound messages waiting in the queue: {count}. They are settled before the conversion mode ends, under its mail safety ({safety}) — none of them is sent after go-live.',
                ['count' => $count, 'safety' => $this->safety($context)->summary()],
            ), $count)];
        }
        return [GoLiveFinding::warning($this->text(
            $context,
            'goLive.trialQueue',
            'Outbound messages waiting in the queue: {count}. The trial mode does not hold mail back — they are sent after go-live.',
            ['count' => $count],
        ), $count)];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        if (!$context->fromConversion()) {
            return [];
        }

        $stats = $this->createService($context)->settleQueue($context->now);
        if ($stats['left'] === 0) {
            return [];
        }
        return [GoLiveFinding::block($this->text(
            $context,
            'goLive.unsettled',
            'Outbound messages that could not be settled under the mail safety of the conversion mode: {count}. Check their last error in the outbound queue and run the transition again; with the data source safety set to drop (shpd-ds ds-mail-safety set drop) every message is settled — it is neither composed nor sent.',
            ['count' => $stats['left']],
        ), $stats['left'])];
    }

    /** Služba fronty se starým režimem zdroje dat — tedy s jeho pojistkou (šev pro testy). */
    protected function createService(GoLiveContext $context): MailOutboxService
    {
        return MailServiceFactory::create($context->dsConfig, $context->db, $context->serverConfig);
    }

    /** Pojistka, pod kterou se fronta vyřídí — stejný výpočet jako v továrně služby. */
    protected function safety(GoLiveContext $context): MailSafetyConfig
    {
        return MailSafetyConfig::forDataSource(MailSafetyConfig::forServer($context->serverConfig), $context->dsConfig);
    }

    /** @param list<string> $states */
    private function count(GoLiveContext $context, array $states): int
    {
        return (int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . MailOutboxService::TABLE . '] WHERE [state] IN %in',
            $states,
        );
    }

    /** @param array<string, scalar> $params */
    private function text(GoLiveContext $context, string $key, string $fallback, array $params): string
    {
        $catalog = $context->config?->cfgItem(self::TEXTS_CFG_ITEM);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $fallback, $params);
    }
}
