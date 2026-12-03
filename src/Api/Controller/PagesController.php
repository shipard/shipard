<?php

declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Response;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageDeclaration;
use Shipard\Core\Page\PageRegistry;
use Shipard\Core\Page\PageRunner;

/**
 * Stránky modulů skládané serverem (tasks/content-pages.md, #194 D1, D3):
 *
 *   GET /_ui/pages/{globalPageId}                 → stránka (`PageResult`)
 *   GET /_ui/pages/{globalPageId}/cards/{cardId}  → líné tělo karty (`PageCardBody`)
 *
 * 401 bez přihlášení, 404 `PAGE_NOT_FOUND` pro stránku, kterou zdroj dat
 * nemá (i stránku vypnutého modulu), 403 pro stránku `adminOnly` bez práv
 * správce — `adminOnly` v navigaci je jen úklid, bariéra je tady — a 404
 * `PAGE_CARD_NOT_FOUND` pro kartu, kterou stránka nezná. Selhání třídy
 * stránky chybou není: `PageRunner` ho zaloguje a pošle 200 s hláškou (D5).
 * Kontext se staví až po kontrole práv.
 */
final class PagesController
{
    /** @param \Closure(string): PageContext $contextFactory kontext pro stránku daného id */
    public function __construct(
        private readonly PageRegistry $registry,
        private readonly PageRunner $runner,
        private readonly \Closure $contextFactory,
    ) {
    }

    public function show(AuthContext $auth, string $pageId): Response
    {
        $declaration = $this->authorized($auth, $pageId);
        if ($declaration instanceof Response) {
            return $declaration;
        }

        return Response::success($this->runner->page($declaration, ($this->contextFactory)($pageId)));
    }

    public function card(AuthContext $auth, string $pageId, string $cardId): Response
    {
        $declaration = $this->authorized($auth, $pageId);
        if ($declaration instanceof Response) {
            return $declaration;
        }

        $body = $this->runner->cardBody($declaration, ($this->contextFactory)($pageId), $cardId);
        if ($body === null) {
            return Response::error('PAGE_CARD_NOT_FOUND', "Page '{$pageId}' has no card '{$cardId}'", 404);
        }

        return Response::success($body);
    }

    private function authorized(AuthContext $auth, string $pageId): PageDeclaration|Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }
        $declaration = $this->registry->get($pageId);
        if ($declaration === null) {
            return Response::error('PAGE_NOT_FOUND', "Page '{$pageId}' not found", 404);
        }
        if ($declaration->adminOnly && !$auth->isAdmin) {
            return Response::error('FORBIDDEN', 'Admin access required', 403);
        }
        return $declaration;
    }
}
