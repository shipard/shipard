<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

use Shipard\Core\Logging\ErrorLogger;

/**
 * Sestavení stránky modulu s izolací (#194 D5) — jediné místo, kde se volá
 * třída stránky. Cokoli z ní vyletí (chybějící třída, výjimka z `build()` /
 * `cardBody()`, porušení kontraktu v {@see PageContract}), se zaloguje
 * a místo stránky nebo těla karty jde chybová hláška: uživatel vidí, že se
 * stránka nesestavila, a zbytek aplikace běží dál.
 */
final class PageRunner
{
    /** Katalog textů jádra pro stránky (hlášky izolace). */
    public const string TEXTS_ITEM = 'core.system.pageTexts';

    public function __construct(private readonly PageRegistry $registry)
    {
    }

    /**
     * Stránka ve tvaru `PageResult::toArray()`; při selhání titulek
     * z deklarace a jediná hláška `danger`.
     *
     * @return array<string, mixed>
     */
    public function page(PageDeclaration $declaration, PageContext $ctx): array
    {
        try {
            return PageContract::result($this->registry->create($declaration)->build($ctx));
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Content page failed: ' . $declaration->id);

            return (new PageResult(
                title: $declaration->name,
                notices: [self::failure($ctx->texts(self::TEXTS_ITEM)->t('buildFailed', 'The page could not be built.'))],
            ))->toArray();
        }
    }

    /**
     * Tělo karty ve tvaru `PageCardBody::toArray()`; `null` = stránka
     * takovou kartu nemá. Při selhání tělo s jedinou hláškou `danger`.
     *
     * @return ?array<string, mixed>
     */
    public function cardBody(PageDeclaration $declaration, PageContext $ctx, string $cardId): ?array
    {
        try {
            $body = $this->registry->create($declaration)->cardBody($ctx, $cardId);

            return $body === null ? null : PageContract::cardBody($body);
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, "Content page card failed: {$declaration->id} / {$cardId}");

            return (new PageCardBody(
                content: self::failure($ctx->texts(self::TEXTS_ITEM)->t('cardFailed', 'The card content could not be loaded.')),
            ))->toArray();
        }
    }

    /** @return array{type: string, tone: string, text: string} */
    private static function failure(string $text): array
    {
        return ['type' => 'notice', 'tone' => 'danger', 'text' => $text];
    }
}
