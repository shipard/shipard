<?php

declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Response;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Core\Status\StatusItemRegistry;

/**
 * Položky stavového řádku — `GET /_ui/status-items` (tasks/status-bar.md,
 * #128 D6).
 *
 * Jen pro přihlášeného uživatele: požadavek bez přihlášení odmítne už
 * `AuthMiddleware`, kontrola tady je druhá pojistka (401). Veřejné `/_app/info`
 * nese jen to, co potřebuje přihlašovací a stavová obrazovka — položky
 * modulů do něj nepatří. Kontext se staví až po kontrole přihlášení.
 */
final class StatusItemsController
{
    /** @param \Closure(): StatusContext $contextFactory */
    public function __construct(
        private readonly StatusItemRegistry $registry,
        private readonly StatusItemCollector $collector,
        private readonly \Closure $contextFactory,
    ) {}

    public function index(AuthContext $auth): Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }

        $context = ($this->contextFactory)();

        return Response::success(['items' => $this->collector->collect($context, $this->registry)]);
    }
}
