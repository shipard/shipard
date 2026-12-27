<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Status;

use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemProvider;

/**
 * Stavy prostředí a zdroje dat ve stavovém řádku (#128 U2) — kopie reálných
 * dat, pojistka odchozí pošty, zkušební režim (#56 D11), zdroj dat jen ke
 * čtení a vypnuté periodické úlohy. Jádro je dodává stejnou cestou jako
 * moduly (D6).
 *
 * Ukazuje se jen odchylka (D5): v klidném stavu je seznam prázdný. Texty
 * jsou v katalogu `core.system.statusTexts`.
 */
final class DataSourceStatusProvider implements StatusItemProvider
{
    public const TEXTS_ITEM = 'core.system.statusTexts';

    public function collect(StatusContext $context): array
    {
        $texts = $context->texts(self::TEXTS_ITEM);
        $items = [];

        if (DataClass::showsRealCopy($context->serverConfig, $context->dsConfig)) {
            $items[] = new StatusItem(
                'core.realCopy',
                StatusItem::GROUP_ENVIRONMENT,
                StatusItem::TONE_WARNING,
                'database',
                $texts->t('realCopy.label', 'Real data copy'),
                $texts->t('realCopy.text', 'Copy of real data — even on a development server these are real records, handle them with care.'),
                10,
            );
        }

        $mailSafetyText = $this->mailSafetyText(
            MailSafetyConfig::forDataSource(MailSafetyConfig::forServer($context->serverConfig), $context->dsConfig),
            $texts,
        );
        if ($mailSafetyText !== null) {
            $items[] = new StatusItem(
                'core.mailSafety',
                StatusItem::GROUP_ENVIRONMENT,
                StatusItem::TONE_INFO,
                'shield',
                $texts->t('mailSafety.label', 'Mail safety'),
                $mailSafetyText,
                20,
            );
        }

        // Zkušební režim (#56 D11) vidí každý přihlášený — data jdou smazat.
        // Režim převodu vlastní štítek nemá: ukazuje ho položka Převod dat
        // doplňku importu a pojistka pošty.
        if ($context->dsConfig->isTrial()) {
            $items[] = new StatusItem(
                'core.trial',
                StatusItem::GROUP_DATA_SOURCE,
                StatusItem::TONE_INFO,
                'info',
                $texts->t('trial.label', 'Trial mode'),
                $texts->t('trial.text', 'The data source is in the trial mode — its data are for trying things out and can be deleted.'),
                5,
            );
        }

        if ($context->dsState === DataSourceState::READ_ONLY) {
            $items[] = new StatusItem(
                'core.readOnly',
                StatusItem::GROUP_DATA_SOURCE,
                StatusItem::TONE_WARNING,
                'lock',
                $texts->t('readOnly.label', 'Read-only'),
                $texts->t('readOnly.text', 'Data source is read-only — changes cannot be saved.'),
                10,
            );
        }

        if (!$context->cronEnabled) {
            $items[] = new StatusItem(
                'core.cronOff',
                StatusItem::GROUP_DATA_SOURCE,
                StatusItem::TONE_INFO,
                'clock',
                $texts->t('cronOff.label', 'Cron off'),
                $texts->t('cronOff.text', 'Scheduled jobs are turned off for this data source — queued mail is not sent, alerts are not evaluated and automatic invoicing does not run.'),
                20,
            );
        }

        return $items;
    }

    /**
     * Věta v bublině štítku „Pojistka pošty“ podle výsledné pojistky zdroje
     * dat (#191 D32, D33): pojistka serveru mluví o serveru, pojistka ze
     * zdroje dat o zdroji dat a režim převodu má vlastní větu.
     */
    private function mailSafetyText(MailSafetyConfig $safety, FeedTexts $texts): ?string
    {
        if ($safety->source === MailSafetyConfig::SOURCE_CONVERSION) {
            return $texts->t('mailSafety.text.conversion', 'The data source is in the conversion mode — mail is held, nothing reaches the real recipients.');
        }
        if ($safety->scope === MailSafetyConfig::SCOPE_DATA_SOURCE) {
            return match ($safety->mode) {
                MailSafetyConfig::MODE_REDIRECT  => $texts->t('mailSafety.text.dataSource.redirect', 'Mail of this data source is redirected — nothing reaches the real recipients.'),
                MailSafetyConfig::MODE_ALLOWLIST => $texts->t('mailSafety.text.dataSource.allowlist', 'Mail of this data source is limited to allowed addresses — nothing reaches other recipients.'),
                MailSafetyConfig::MODE_DROP      => $texts->t('mailSafety.text.dataSource.drop', 'Mail of this data source is held — nothing reaches the real recipients.'),
                default                          => null,
            };
        }
        return match ($safety->mode) {
            MailSafetyConfig::MODE_REDIRECT  => $texts->t('mailSafety.text.redirect', 'Mail on this server is redirected — nothing reaches the real recipients.'),
            MailSafetyConfig::MODE_ALLOWLIST => $texts->t('mailSafety.text.allowlist', 'Mail on this server is limited to allowed addresses — nothing reaches other recipients.'),
            MailSafetyConfig::MODE_DROP      => $texts->t('mailSafety.text.drop', 'Mail on this server is held — nothing reaches the real recipients.'),
            default                          => null,
        };
    }
}
