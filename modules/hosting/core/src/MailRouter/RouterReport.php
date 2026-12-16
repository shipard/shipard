<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

/**
 * Report mail-routeru `shpd.mailRouter.report.v1` (#208 D9–D11, U16,
 * kontrakt docs/hosting.md §5.3a). **Jediné místo, které zná tvar
 * reportu**: `fromArray()` čte a validuje tělo a vrací hodnotový objekt,
 * nebo nálezy s cestami. Zápis dělá `RouterReportStore`, snímek pak čte
 * `RouterSnapshot`.
 *
 * Do hostingu jde jen to, co objekt sám vyjmenuje (`snapshot()`, řádky
 * počtů) — neznámé klíče payloadu zahodí, adresy ani Message-ID nikdy
 * nenese. Neznámá jména služeb projdou (hosting je hlídá všechny).
 */
final class RouterReport
{
    public const string FORMAT = 'shpd.mailRouter.report.v1';

    /** Nejdelší okno reportu ve dnech (§5.3a). */
    public const int MAX_WINDOW_DAYS = 14;

    public const array VERDICTS = ['reject', 'defer'];

    public const int MAX_SERVICES = 32;

    private const string KEY_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';
    private const string REASON_PATTERN = '/\A[a-z_]{1,40}\z/';
    private const string SERVICE_PATTERN = '/\A[A-Za-z0-9@._-]{1,64}\z/';
    private const string SERVICE_STATE_PATTERN = '/\A[a-z-]{1,32}\z/';
    private const string VERSION_PATTERN = '/\A[A-Za-z0-9.+_-]{1,40}\z/';
    private const string REVISION_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';
    private const string DATETIME_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})\z/';

    /**
     * @param array{version: string, revision: ?string, schemaVersion: int} $router
     * @param array<string, string> $services
     * @param array{pending: int, inFlight: int, inFlightStale: int, deadLetter: int, oldestPendingAge: ?int} $queue
     * @param array{valid: bool, hosts: int, dataSources: int, syncConfigured: bool, lastSyncOkAt: ?string, changedAt: ?string} $lookup
     * @param list<array{day: string, key: string, accepted: int, delivered: int, deadLetter: int}> $dataSources sečtené podle (day, key)
     * @param list<array{day: string, verdict: string, reason: string, count: int}> $refusals sečtené podle (day, verdict, reason)
     */
    private function __construct(
        public readonly string $generatedAt,
        public readonly array $router,
        public readonly array $services,
        public readonly array $queue,
        public readonly array $lookup,
        public readonly string $windowFrom,
        public readonly string $windowTo,
        public readonly array $dataSources,
        public readonly array $refusals,
    ) {}

    /** @param array<mixed> $body dekódované tělo požadavku */
    public static function fromArray(array $body): self|RouterReportFindings
    {
        $v = new RouterReportValidator();

        if (!array_key_exists('format', $body)) {
            $v->add('format', 'required', 'format is required');
            return new RouterReportFindings($v->findings());
        }
        if ($body['format'] !== self::FORMAT) {
            return new RouterReportFindings(
                [['path' => 'format', 'code' => 'unsupported', 'message' => 'Unsupported report format']],
                formatUnsupported: true,
            );
        }

        $generatedAt = $v->string($body, 'generatedAt', 'generatedAt', self::DATETIME_PATTERN);

        $routerIn = $v->object($body, 'router', 'router');
        $router = [
            'version' => $v->string($routerIn, 'version', 'router.version', self::VERSION_PATTERN) ?? '',
            'revision' => $v->string($routerIn, 'revision', 'router.revision', self::REVISION_PATTERN, nullable: true),
            'schemaVersion' => $v->count($routerIn, 'schemaVersion', 'router.schemaVersion') ?? 0,
        ];

        $services = [];
        $servicesIn = $v->object($body, 'services', 'services');
        if (count($servicesIn) > self::MAX_SERVICES) {
            $v->add('services', 'tooMany', 'At most ' . self::MAX_SERVICES . ' services');
        }
        foreach ($servicesIn as $name => $state) {
            $name = (string) $name;
            if (preg_match(self::SERVICE_PATTERN, $name) !== 1) {
                $v->add('services', 'format', 'Invalid service name');
                continue;
            }
            if (!is_string($state) || preg_match(self::SERVICE_STATE_PATTERN, $state) !== 1) {
                $v->add('services.' . $name, 'format', 'Invalid service state');
                continue;
            }
            $services[$name] = $state;
        }
        ksort($services, SORT_STRING);

        $queueIn = $v->object($body, 'queue', 'queue');
        $queue = [
            'pending' => $v->count($queueIn, 'pending', 'queue.pending') ?? 0,
            'inFlight' => $v->count($queueIn, 'inFlight', 'queue.inFlight') ?? 0,
            'inFlightStale' => $v->count($queueIn, 'inFlightStale', 'queue.inFlightStale') ?? 0,
            'deadLetter' => $v->count($queueIn, 'deadLetter', 'queue.deadLetter') ?? 0,
            'oldestPendingAge' => $v->count($queueIn, 'oldestPendingAge', 'queue.oldestPendingAge', nullable: true),
        ];

        $lookupIn = $v->object($body, 'lookup', 'lookup');
        $lookup = [
            'valid' => $v->bool($lookupIn, 'valid', 'lookup.valid') ?? false,
            'hosts' => $v->count($lookupIn, 'hosts', 'lookup.hosts') ?? 0,
            'dataSources' => $v->count($lookupIn, 'dataSources', 'lookup.dataSources') ?? 0,
            'syncConfigured' => $v->bool($lookupIn, 'syncConfigured', 'lookup.syncConfigured') ?? false,
            'lastSyncOkAt' => $v->string($lookupIn, 'lastSyncOkAt', 'lookup.lastSyncOkAt', self::DATETIME_PATTERN, nullable: true),
            'changedAt' => $v->string($lookupIn, 'changedAt', 'lookup.changedAt', self::DATETIME_PATTERN, nullable: true),
        ];

        $windowIn = $v->object($body, 'window', 'window');
        $from = $v->day($windowIn, 'from', 'window.from');
        $to = $v->day($windowIn, 'to', 'window.to');
        $windowOk = $from !== null && $to !== null;
        if ($windowOk && $from > $to) {
            $v->add('window', 'order', 'window.from must not be after window.to');
            $windowOk = false;
        }
        if ($windowOk && self::daysBetween($from, $to) + 1 > self::MAX_WINDOW_DAYS) {
            $v->add('window', 'tooLong', 'Window spans more than ' . self::MAX_WINDOW_DAYS . ' days');
            $windowOk = false;
        }
        $inWindow = static fn (?string $day): bool => $windowOk && $day !== null && $day >= $from && $day <= $to;

        $dataSources = [];
        foreach ($v->list($body, 'dataSources', 'dataSources') as $i => $item) {
            $path = 'dataSources.' . $i;
            if (!is_array($item) || array_is_list($item) && $item !== []) {
                $v->add($path, 'type', 'Item must be an object');
                continue;
            }
            $day = $v->day($item, 'day', $path . '.day');
            if ($day !== null && $windowOk && !$inWindow($day)) {
                $v->add($path . '.day', 'outOfWindow', 'Day lies outside the window');
            }
            $key = $v->string($item, 'key', $path . '.key', self::KEY_PATTERN);
            $accepted = $v->count($item, 'accepted', $path . '.accepted');
            $delivered = $v->count($item, 'delivered', $path . '.delivered');
            $deadLetter = $v->count($item, 'deadLetter', $path . '.deadLetter');
            if ($day === null || $key === null || $accepted === null || $delivered === null || $deadLetter === null) {
                continue;
            }
            $k = $day . "\0" . $key;
            $dataSources[$k] ??= ['day' => $day, 'key' => $key, 'accepted' => 0, 'delivered' => 0, 'deadLetter' => 0];
            $dataSources[$k]['accepted'] += $accepted;
            $dataSources[$k]['delivered'] += $delivered;
            $dataSources[$k]['deadLetter'] += $deadLetter;
        }

        $refusals = [];
        foreach ($v->list($body, 'refusals', 'refusals') as $i => $item) {
            $path = 'refusals.' . $i;
            if (!is_array($item) || array_is_list($item) && $item !== []) {
                $v->add($path, 'type', 'Item must be an object');
                continue;
            }
            $day = $v->day($item, 'day', $path . '.day');
            if ($day !== null && $windowOk && !$inWindow($day)) {
                $v->add($path . '.day', 'outOfWindow', 'Day lies outside the window');
            }
            $verdict = $item['verdict'] ?? null;
            if (!array_key_exists('verdict', $item)) {
                $v->add($path . '.verdict', 'required', 'verdict is required');
                $verdict = null;
            } elseif (!in_array($verdict, self::VERDICTS, true)) {
                $v->add($path . '.verdict', 'format', 'verdict must be one of ' . implode(', ', self::VERDICTS));
                $verdict = null;
            }
            $reason = $v->string($item, 'reason', $path . '.reason', self::REASON_PATTERN);
            $count = $v->count($item, 'count', $path . '.count');
            if ($day === null || $verdict === null || $reason === null || $count === null) {
                continue;
            }
            $k = $day . "\0" . $verdict . "\0" . $reason;
            $refusals[$k] ??= ['day' => $day, 'verdict' => $verdict, 'reason' => $reason, 'count' => 0];
            $refusals[$k]['count'] += $count;
        }

        if ($v->findings() !== []) {
            return new RouterReportFindings($v->findings());
        }

        ksort($dataSources, SORT_STRING);
        ksort($refusals, SORT_STRING);

        return new self(
            (string) $generatedAt,
            $router,
            $services,
            $queue,
            $lookup,
            (string) $from,
            (string) $to,
            array_values($dataSources),
            array_values($refusals),
        );
    }

    /**
     * Snímek pro `hosting_core_mail_routers.last_report` — jen známé klíče
     * (čte ho `RouterSnapshot`).
     *
     * @return array{generatedAt: string, router: array<string, mixed>, services: array<string, string>, queue: array<string, ?int>, lookup: array<string, mixed>}
     */
    public function snapshot(): array
    {
        return [
            'generatedAt' => $this->generatedAt,
            'router' => $this->router,
            'services' => $this->services,
            'queue' => $this->queue,
            'lookup' => $this->lookup,
        ];
    }

    /** @return list<string> různé klíče zdrojů dat v reportu */
    public function dataSourceKeys(): array
    {
        return array_values(array_unique(array_column($this->dataSources, 'key')));
    }

    private static function daysBetween(string $from, string $to): int
    {
        $a = new \DateTimeImmutable($from . ' 00:00:00', new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($to . ' 00:00:00', new \DateTimeZone('UTC'));
        return (int) $a->diff($b)->days;
    }
}
