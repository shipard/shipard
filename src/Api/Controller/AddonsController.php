<?php

declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Response;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\AddonChannel;
use Shipard\Core\Module\AddonPlan;
use Shipard\Core\Module\AddonRuleException;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableChecks;
use Shipard\Core\Module\ModuleDisableFinding;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Server\DataSourceUpgradeLock;

/**
 * Doplňky zdroje dat — stránka Doplňky v Nastavení (#178 D1–D12):
 *
 *   GET  /_ui/addons                       doplňky se stavem, běžící změna, historie
 *   GET  /_ui/addons/{id}/disable-check    nálezy kontrol před vypnutím
 *   POST /_ui/addons/{id}/enable           zapnutí na pozadí → 202
 *   POST /_ui/addons/{id}/disable          vypnutí na pozadí → 202
 *   POST /_ui/addons/{id}/finish           dokončení nedokončené změny → 202
 *
 * Jen pro administrátora s přihlášením (D1): `adminOnly` na panelu je úklid
 * navigace, bariéra je tady — nepřihlášený 401, ostatní 403.
 *
 * Controller sám nic nepočítá: co jde zapnout a vypnout, říká
 * {@see DataSourceAddons} (D3, D12), kontroly před vypnutím
 * {@see ModuleDisableChecks} (D10), stav změn {@see ModuleChangeLog}. Změnu
 * neprovádí — po ověření založí řádek evidence a spustí odpojený
 * `shpd-ds ds-module … --change=<id>` (D4); `ds-upgrade` uvnitř requestu
 * neběží. Ve zdroji dat běží nejvýš jedna změna: druhý požadavek, i během
 * upgradu z nasazení, dostane 409.
 *
 * Služby se ptá vždy kanálem aplikace ({@see AddonChannel::App}, #216 D5):
 * vypnutý doplněk s `offer: none` v seznamu není, zapnutý je v něm jako
 * spravovaný správcem serveru (`managed`) bez akcí a všechny změnové
 * endpointy i `disable-check` ho odmítnou 422 `notOffered`.
 *
 * Změnové akce nejsou v `ReadOnlyPolicy` — zdroj dat ve stavu `read_only`
 * je odmítne 403 (D9), čtení projde.
 */
final class AddonsController
{
    private const int HISTORY_LIMIT = 10;

    private ?DataSourceAddons $addons = null;

    /**
     * @param \Closure(): DataSourceAddons $addonsFactory moduly zdroje dat — volá se až po kontrole práv
     * @param \Closure(): ModuleDisableCheckContext $checkContextFactory kontext kontrol v jazyce požadavku
     * @param \Closure(string, string, int): bool $spawner (akce ds-module, id modulu, id změny) → proces spuštěn
     * @param \Closure(string): list<array{title: string, url: string}> $helpLinks stránky nápovědy modulu
     * @param \Closure(list<int>): array<int, string> $userNames id uživatele → jméno
     */
    public function __construct(
        private readonly \Closure $addonsFactory,
        private readonly ModuleChangeLog $changeLog,
        private readonly DataSourceUpgradeLock $lock,
        private readonly \Closure $checkContextFactory,
        private readonly \Closure $spawner,
        private readonly \Closure $helpLinks,
        private readonly \Closure $userNames,
        private readonly string $language,
    ) {
    }

    public function list(AuthContext $auth): Response
    {
        if (($denied = self::denied($auth)) !== null) {
            return $denied;
        }

        $addons = $this->addons();
        $available = $this->changeLog->available();
        $lockHeld = $this->lock->isHeld();
        $now = $this->changeLog->now();

        $running = $available ? $this->changeLog->running($lockHeld) : null;
        $history = $available ? $this->changeLog->recent(self::HISTORY_LIMIT) : [];
        $busy = $lockHeld || $running !== null;

        $snapshot = $addons->snapshot(AddonChannel::App)['addons'];
        $lastChanges = [];
        foreach ($snapshot as $addon) {
            $lastChanges[$addon['id']] = $available ? $this->changeLog->lastOf($addon['id']) : null;
        }

        $names = $this->namesOf([
            ...$history,
            ...array_values(array_filter($lastChanges)),
            ...($running !== null ? [$running] : []),
        ]);

        $rows = [];
        foreach ($snapshot as $addon) {
            /** @var ModuleDefinition $definition */
            $definition = $addon['definition'];
            $id = $addon['id'];
            $last = $lastChanges[$id];

            $state = $addon['state'];
            $actions = [];
            $incomplete = $last !== null && $last->isOpenIncomplete($lockHeld, $now);

            if ($running !== null && $running->module === $id) {
                $state = 'running';
            } elseif ($incomplete) {
                $state = 'incomplete';
                $actions = ['finish'];
            } elseif ($state === DataSourceAddons::STATE_DISABLED) {
                $actions = $this->allowed(static fn () => $addons->planEnable($id, AddonChannel::App)) ? ['enable'] : [];
            } elseif ($state === DataSourceAddons::STATE_ENABLED) {
                $actions = $this->allowed(static fn () => $addons->planDisable($id, AddonChannel::App)) ? ['disable'] : [];
            }
            if ($addon['managed']) {
                // Spravuje správce serveru (#216 D5): žádná akce, ani
                // Dokončit — nedokončenou změnu dokončí konzole nebo další
                // `ds-upgrade`.
                $actions = [];
            }

            $row = [
                'id' => $id,
                'name' => $definition->localizedName($this->language),
                'description' => $definition->localizedDescription($this->language),
                'state' => $state,
                'managed' => $addon['managed'],
                'requiredBy' => $this->moduleRefs($addon['requiredBy']),
                'help' => ($this->helpLinks)($id),
                // Bez evidence změn nejde změnu založit, během jiné změny nebo
                // upgradu se další nespouští.
                'actions' => $available && !$busy ? $actions : [],
                'lastChange' => $last === null ? null : $this->changeRow($last, $lockHeld, $now, $names),
            ];
            if ($state === 'incomplete' && $last !== null) {
                $row['message'] = $last->message;
                $row['outputTail'] = $last->outputTail;
            }
            $rows[] = $row;
        }

        return Response::success([
            'addons' => $rows,
            'change' => $running === null ? null : $this->changeRow($running, $lockHeld, $now, $names),
            'history' => array_map(fn (ModuleChange $change): array => $this->changeRow($change, $lockHeld, $now, $names), $history),
            'busy' => $busy,
            'available' => $available,
        ]);
    }

    public function disableCheck(AuthContext $auth, string $id): Response
    {
        if (($denied = self::denied($auth)) !== null) {
            return $denied;
        }
        if (($notFound = $this->notAnAddon($id)) !== null) {
            return $notFound;
        }

        try {
            $plan = $this->addons()->planDisable($id, AddonChannel::App);
        } catch (AddonRuleException $e) {
            return $this->ruleError($e);
        }
        $findings = $this->findingsOf($plan);

        return Response::success([
            'findings' => ModuleDisableChecks::toArrays($findings),
            'modules' => $this->moduleRefs(array_map(static fn (ModuleDefinition $m): string => $m->id, $plan->deactivated)),
            'blocked' => ModuleDisableChecks::hasBlock($findings),
            'fingerprint' => ModuleDisableChecks::fingerprint($findings),
        ]);
    }

    public function enable(AuthContext $auth, string $id): Response
    {
        if (($denied = self::denied($auth)) !== null) {
            return $denied;
        }
        if (($notFound = $this->notAnAddon($id)) !== null) {
            return $notFound;
        }

        try {
            $this->addons()->planEnable($id, AddonChannel::App);
        } catch (AddonRuleException $e) {
            return $this->ruleError($e);
        }

        return $this->start($auth, $id, ModuleChange::ACTION_ENABLE, 'enable');
    }

    /** @param array<string, mixed>|null $body `{acknowledgeWarnings, fingerprint}` */
    public function disable(AuthContext $auth, string $id, ?array $body): Response
    {
        if (($denied = self::denied($auth)) !== null) {
            return $denied;
        }
        if (($notFound = $this->notAnAddon($id)) !== null) {
            return $notFound;
        }

        try {
            $plan = $this->addons()->planDisable($id, AddonChannel::App);
        } catch (AddonRuleException $e) {
            return $this->ruleError($e);
        }

        $findings = $this->findingsOf($plan);
        $details = [
            'findings' => ModuleDisableChecks::toArrays($findings),
            'fingerprint' => ModuleDisableChecks::fingerprint($findings),
        ];
        if (ModuleDisableChecks::hasBlock($findings)) {
            // V aplikaci blok přebít nejde (D10) — `--force` je jen v konzoli.
            return Response::error('ADDON_DISABLE_BLOCKED', 'The add-on cannot be disabled — the checks before disabling block it', 409, $details);
        }
        if ($findings !== []) {
            // Varování musí uživatel potvrdit, a to přesně ta, která teď
            // platí: otisk z dialogu se porovná s aktuálními nálezy.
            $acknowledged = ($body['acknowledgeWarnings'] ?? false) === true
                && is_string($body['fingerprint'] ?? null)
                && hash_equals($details['fingerprint'], $body['fingerprint']);
            if (!$acknowledged) {
                return Response::error('ADDON_DISABLE_UNCONFIRMED', 'The warnings before disabling were not confirmed, or they changed', 409, $details);
            }
        }

        return $this->start($auth, $id, ModuleChange::ACTION_DISABLE, 'disable', $details['findings']);
    }

    public function finish(AuthContext $auth, string $id): Response
    {
        if (($denied = self::denied($auth)) !== null) {
            return $denied;
        }
        if (($notFound = $this->notAnAddon($id)) !== null) {
            return $notFound;
        }

        try {
            $this->addons()->planFinish($id, AddonChannel::App);
        } catch (AddonRuleException $e) {
            return $this->ruleError($e);
        }
        if (!$this->changeLog->available()) {
            return self::historyUnavailable();
        }

        $last = $this->changeLog->lastOf($id);
        if ($last === null || !$last->isOpenIncomplete($this->lock->isHeld(), $this->changeLog->now())) {
            return Response::error('ADDON_NOT_INCOMPLETE', 'The add-on has no unfinished change', 409);
        }

        return $this->start($auth, $id, ModuleChange::ACTION_UPGRADE, 'finish');
    }

    /**
     * Založí změnu a spustí její proces. Zámek zdroje dat drží jen po dobu
     * založení řádku a spawnu: dva souběžné požadavky tak nezaloží dvě
     * změny, a proces si zámek hned po uvolnění vezme sám.
     *
     * @param list<array<string, mixed>> $findings nálezy, které uživatel potvrdil
     */
    private function start(AuthContext $auth, string $id, string $action, string $cliAction, array $findings = []): Response
    {
        if (!$this->changeLog->available()) {
            return self::historyUnavailable();
        }

        try {
            $acquired = $this->lock->tryAcquire();
        } catch (\RuntimeException $e) {
            ErrorLogger::error('addons: the data source upgrade lock cannot be taken', ['error' => $e->getMessage()]);
            return Response::error('INTERNAL_ERROR', 'The data source upgrade lock cannot be taken', 500);
        }
        if (!$acquired) {
            // Zámek drží jiná změna, nebo upgrade z nasazení.
            return self::changeRunning();
        }

        try {
            // Zámek držíme my: `running` řádek je buď čerstvě založený jiným
            // požadavkem (proces ještě nenastartoval), nebo přerušený.
            if ($this->changeLog->running(false) !== null) {
                return self::changeRunning();
            }

            $change = $this->changeLog->start(
                $id,
                $action,
                ModuleChange::SOURCE_APP,
                user: $auth->userId,
                findings: $findings,
            );

            if (!($this->spawner)($cliAction, $id, $change->id)) {
                $this->changeLog->close($change->id, ModuleChange::STATE_FAILED, 'The change process could not be started');
                return Response::error('ADDON_SPAWN_FAILED', 'The change could not be started', 500);
            }
        } finally {
            $this->lock->release();
        }

        ErrorLogger::info('module change started', [
            'user' => $auth->userId,
            'module' => $id,
            'action' => $action,
            'change' => $change->id,
        ]);

        $names = $this->namesOf([$change]);
        return Response::success(
            ['change' => $this->changeRow($change, false, $this->changeLog->now(), $names)],
            202,
        );
    }

    private static function denied(AuthContext $auth): ?Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }
        // API klíč administrátora nemá; kontrola typu tokenu je pojistka —
        // změnu modulů dělá přihlášený člověk, je zapsaná na jeho jméno.
        if (!$auth->isAdmin || $auth->tokenType !== 'session' || $auth->userId === null) {
            return Response::error('FORBIDDEN', 'Admin access required', 403);
        }
        return null;
    }

    private static function changeRunning(): Response
    {
        return Response::error('ADDON_CHANGE_RUNNING', 'Another module change or an upgrade of this data source is running', 409);
    }

    private static function historyUnavailable(): Response
    {
        return Response::error('ADDON_HISTORY_UNAVAILABLE', 'The data source is not upgraded yet — the change history is missing', 409);
    }

    private function addons(): DataSourceAddons
    {
        return $this->addons ??= ($this->addonsFactory)();
    }

    /** 404 pro id, které není doplněk (i pro existující modul jádra). */
    private function notAnAddon(string $id): ?Response
    {
        $definition = $this->addons()->definition($id);
        if ($definition === null || $definition->kind !== ModuleKind::Addon) {
            return Response::error('ADDON_NOT_FOUND', "Add-on '{$id}' not found", 404);
        }
        return null;
    }

    private function ruleError(AddonRuleException $e): Response
    {
        return Response::error('ADDON_RULES', $e->getMessage(), 422, [[
            'code' => $e->rule,
            'module' => $e->moduleId,
            'messages' => $e->messages,
            'requiredBy' => $this->moduleRefs($e->requiredBy),
            'prerequisites' => $this->moduleRefs($e->prerequisites),
        ]]);
    }

    /** @param callable(): AddonPlan $plan */
    private function allowed(callable $plan): bool
    {
        try {
            $plan();
            return true;
        } catch (AddonRuleException) {
            return false;
        }
    }

    /** @return list<ModuleDisableFinding> */
    private function findingsOf(AddonPlan $plan): array
    {
        $withChecks = array_values(array_filter(
            $plan->deactivated,
            static fn (ModuleDefinition $module): bool => $module->disableChecks !== [],
        ));
        return $withChecks === [] ? [] : ModuleDisableChecks::run($withChecks, ($this->checkContextFactory)());
    }

    /**
     * @param list<string> $ids
     * @return list<array{id: string, name: string}>
     */
    private function moduleRefs(array $ids): array
    {
        $refs = [];
        foreach ($ids as $id) {
            $refs[] = ['id' => $id, 'name' => $this->moduleName($id)];
        }
        return $refs;
    }

    private function moduleName(string $id): string
    {
        return $this->addons()->definition($id)?->localizedName($this->language) ?? $id;
    }

    /**
     * @param list<ModuleChange> $changes
     * @return array<int, string> id uživatele → jméno
     */
    private function namesOf(array $changes): array
    {
        $ids = [];
        foreach ($changes as $change) {
            if ($change->user !== null) {
                $ids[$change->user] = true;
            }
        }
        return $ids === [] ? [] : ($this->userNames)(array_keys($ids));
    }

    /**
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function changeRow(ModuleChange $change, bool $lockHeld, \DateTimeImmutable $now, array $names): array
    {
        return [
            'id' => $change->id,
            'module' => $change->module,
            'moduleName' => $this->moduleName($change->module),
            'action' => $change->action,
            'source' => $change->source,
            'userName' => $change->user !== null ? ($names[$change->user] ?? null) : null,
            'osUser' => $change->osUser,
            'state' => $change->effectiveState($lockHeld, $now),
            'interrupted' => $change->isInterrupted($lockHeld, $now),
            'completedLater' => $change->completedLater?->format(DATE_ATOM),
            'forced' => $change->forced,
            'message' => $change->message,
            'created' => $change->created->format(DATE_ATOM),
            'finished' => $change->finished?->format(DATE_ATOM),
        ];
    }
}
