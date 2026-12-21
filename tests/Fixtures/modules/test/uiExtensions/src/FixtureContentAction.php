<?php

declare(strict_types=1);

namespace Shipard\Module\Test\UiExtensions;

use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;

/**
 * Fixture (#220 D7): akce, jejíž výsledek nese obsah pro okno výsledku —
 * odkaz složený ze základní adresy zdroje dat v kontextu. Záznam druhu
 * `broken` vrací blok mimo kontrakt (výjimka při složení výsledku).
 */
class FixtureContentAction implements RecordAction
{
    public const string SECRET = 'one-time-secret-token';

    /** `baseUrl` kontextu při posledním provedení. */
    public static ?string $executedBaseUrl = null;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return true;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor('Fixture link');
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        self::$executedBaseUrl = $context->baseUrl;
        $link = $context->baseUrl . '/app/?token=' . self::SECRET;

        if (($record['kind'] ?? null) === 'broken') {
            return RecordActionResult::success('Link created')
                ->withContent([['type' => 'code', 'text' => $link, 'copy' => 'yes']]);
        }

        return RecordActionResult::info('Link created')->withContent([
            ['type' => 'code', 'text' => $link, 'copy' => true],
            ['type' => 'hint', 'text' => 'Shown once.'],
        ]);
    }
}
