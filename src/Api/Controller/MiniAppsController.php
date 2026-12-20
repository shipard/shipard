<?php

declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppDeclaration;
use Shipard\Core\MiniApp\MiniAppOutcome;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;

/**
 * Miniaplikace (tasks/mini-apps-core.md, #184 U4, U5):
 *
 *   GET  /_ui/mini-apps                       → miniaplikace dostupné uživateli
 *   GET  /_ui/mini-apps/{id}/op/{operace}     → operace čtení (query parametry)
 *   POST /_ui/mini-apps/{id}/op/{operace}     → operace zápisu (JSON tělo)
 *
 * 401 bez přihlášení, 404 `MINI_APP_NOT_FOUND` pro miniaplikaci, kterou
 * zdroj dat nemá (i miniaplikaci vypnutého modulu), 403 pro `adminOnly` bez
 * práv správce, 404 `MINI_APP_OPERATION_NOT_FOUND` pro operaci, kterou
 * třída nezná, 405 pro operaci volanou jinou metodou, 422
 * `MINI_APP_INVALID` s `details[]` pro neplatný vstup a 500
 * `MINI_APP_FAILED` bez podrobností, když třída selže (`MiniAppRunner`).
 *
 * Zápis ve zdroji dat jen ke čtení sem nedojde: `ReadOnlyPolicy` akci
 * `write` nepovoluje, odpověď je 403 `DS_READ_ONLY` bez ohledu na to, co
 * třída dělá. Kontext se staví až po kontrole práv.
 */
final class MiniAppsController
{
    /** @param \Closure(string): MiniAppContext $contextFactory kontext pro miniaplikaci daného id */
    public function __construct(
        private readonly MiniAppRegistry $registry,
        private readonly MiniAppRunner $runner,
        private readonly \Closure $contextFactory,
    ) {
    }

    public function index(AuthContext $auth): Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }

        return Response::success(array_map(
            static fn (MiniAppDeclaration $app): array => $app->toListItem(),
            $this->registry->availableTo($auth->isAdmin),
        ));
    }

    /** Operace čtení — vstup jsou query parametry. */
    public function read(AuthContext $auth, Request $request, string $appId, string $operation): Response
    {
        return $this->operation($auth, $appId, $operation, 'GET', $request->getQueryParams());
    }

    /** Operace zápisu — vstup je JSON tělo (objekt; chybějící tělo = prázdný vstup). */
    public function write(AuthContext $auth, Request $request, string $appId, string $operation): Response
    {
        return $this->operation($auth, $appId, $operation, 'POST', $request->getBody() ?? []);
    }

    /**
     * @param 'GET'|'POST' $method
     * @param array<string, mixed> $input
     */
    private function operation(AuthContext $auth, string $appId, string $operation, string $method, array $input): Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }
        $declaration = $this->registry->get($appId);
        if ($declaration === null) {
            return Response::error('MINI_APP_NOT_FOUND', "Mini app '{$appId}' not found", 404);
        }
        if ($declaration->adminOnly && !$auth->isAdmin) {
            return Response::error('FORBIDDEN', 'Admin access required', 403);
        }

        $outcome = $this->runner->run($declaration, $operation, $method, $input, ($this->contextFactory)($appId));

        return match ($outcome->status) {
            MiniAppOutcome::OK => Response::success($outcome->data),
            MiniAppOutcome::OPERATION_NOT_FOUND => Response::error(
                'MINI_APP_OPERATION_NOT_FOUND',
                "Mini app '{$appId}' has no operation '{$operation}'",
                404,
            ),
            MiniAppOutcome::METHOD_NOT_ALLOWED => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405)
                ->withHeader('Allow', (string) $outcome->allowedMethod),
            MiniAppOutcome::INVALID => Response::error('MINI_APP_INVALID', 'Mini app input is not valid', 422, $outcome->details),
            default => Response::error('MINI_APP_FAILED', 'Mini app operation failed', 500),
        };
    }
}
