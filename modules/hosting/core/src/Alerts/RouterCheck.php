<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Api\HostingApiKeyAuthenticator;
use Shipard\Core\Alerts\AlertCheck;
use Shipard\Core\Alerts\AlertFinding;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportStore;
use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * Společná báze upozornění na stav mail-routeru (#208 D12, U21,
 * docs/hosting.md §5.3a): hlídá jen živé routery (`docState` podle
 * `HostingApiKeyAuthenticator::ACTIVE_DOC_STATES`), snímek posledního
 * reportu čte přes `RouterSnapshot`. Nález má `findingKey`
 * `router:<id>` (s tématem `router:<id>:<téma>`), vazbu na řádek routeru
 * a akci `open_detail` na detail routeru. Texty z katalogu
 * `hosting.core.texts`; prahy jsou konstanty konkrétních checků.
 */
abstract class RouterCheck extends AlertCheck
{
    public const int ROUTERS_TABLE_ID = 434;
    public const string VIEWER_ID = 'hosting.core.mailRouters';

    /**
     * Nálezy jednoho routeru.
     *
     * @param array<string, mixed> $router řádek (`id`, `name`, `created`)
     * @return list<AlertFinding>
     */
    abstract protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array;

    public function run(): array
    {
        $now = $this->now();
        $t = Texts::of($this->config);
        $findings = [];
        foreach ($this->routers() as $router) {
            array_push($findings, ...$this->check($router, RouterSnapshot::fromRow($router), $now, $t));
        }
        return $findings;
    }

    /** Přepisuje test. */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /**
     * Živé routery (přepisuje test).
     *
     * @return list<array<string, mixed>>
     */
    protected function routers(): array
    {
        return $this->db->fetchAll(
            'SELECT id, name, created, last_report_at, last_report FROM ' . RouterReportStore::ROUTERS
            . ' WHERE docState IN %in ORDER BY id ASC',
            HostingApiKeyAuthenticator::ACTIVE_DOC_STATES,
        );
    }

    /**
     * @param array<string, mixed> $router
     * @param array<string, mixed> $context
     */
    protected function finding(
        array $router,
        string $severity,
        string $title,
        string $message,
        Texts $t,
        ?string $topic = null,
        array $context = [],
    ): AlertFinding {
        $id = (int) $router['id'];
        return new AlertFinding(
            findingKey: 'router:' . $id . ($topic !== null ? ':' . $topic : ''),
            title: $title,
            message: $message,
            severity: $severity,
            subjectTableId: self::ROUTERS_TABLE_ID,
            subjectRowId: $id,
            actions: [[
                'id'      => 'open_router',
                'label'   => $t->t('alert.openRouter', 'Open router'),
                'kind'    => 'open_detail',
                'primary' => true,
                'target'  => ['viewerId' => self::VIEWER_ID, 'recordId' => $id, 'tabId' => 'state'],
            ]],
            context: ['router' => $id] + $context,
        );
    }

    /** Čas pro text nálezu v časové zóně hostingu. */
    protected function displayTime(\DateTimeInterface $time): string
    {
        $local = \DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        return (string) DisplayDate::dateTime($local->format('Y-m-d H:i:s'), $this->language);
    }

    protected static function minutes(int $seconds): int
    {
        return intdiv(max(0, $seconds), 60);
    }
}
