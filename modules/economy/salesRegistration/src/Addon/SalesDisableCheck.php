<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\SalesRegistration\Addon;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableFinding;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleStore;
use Shipard\Module\Economy\SalesRegistration\RegistrationDocument;
use Shipard\Module\Economy\SalesRegistration\Texts;

/**
 * Kontrola před vypnutím doplňku Evidence tržeb (`disableChecks`, #178 D10,
 * U5):
 *
 *  - **blok** — neuzavřené tržby ({@see SaleState::OPEN}: čekají na odeslání,
 *    odesílají se, selhaly). Frontu posílá úloha cronu doplňku; po vypnutí
 *    by tržby zůstaly neodeslané a povinnost nesplněná;
 *  - **varování** — registrace V pořádku platná k dnešku: doklady by se
 *    přestaly evidovat. Platnost se počítá stejně jako v upozorněních na
 *    certifikát (`CertificateCheck`).
 */
final class SalesDisableCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        $t = Texts::of($context->config);
        $findings = [];

        $open = (int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . SaleStore::SALES . '] WHERE [state] IN %in',
            SaleState::OPEN,
        );
        if ($open > 0) {
            $findings[] = ModuleDisableFinding::block(
                $t->t(
                    'disableCheck.openSales',
                    'Sales that are not registered yet (pending, being sent or failed): {count}. With the add-on disabled they would never be sent.',
                    ['count' => $open],
                ),
                $open,
            );
        }

        $valid = $this->validRegistrations($context);
        if ($valid > 0) {
            $findings[] = ModuleDisableFinding::warning(
                $t->t(
                    'disableCheck.validRegistrations',
                    'Valid sales registrations: {count}. Sales from documents will no longer be registered.',
                    ['count' => $valid],
                ),
                $valid,
            );
        }

        return $findings;
    }

    /** Registrace V pořádku, do jejichž platnosti dnešek spadá. */
    private function validRegistrations(ModuleDisableCheckContext $context): int
    {
        $today = $this->today();
        $count = 0;
        $rows = $context->db->fetchAll(
            'SELECT [valid_from], [valid_to] FROM [' . RegistrationDocument::TABLE . '] WHERE [docState] = %i',
            RegistrationDocument::STATE_CONFIRMED,
        );
        foreach ($rows as $row) {
            $from = RegistrationDocument::dateOf($row['valid_from'] ?? null);
            $to = RegistrationDocument::dateOf($row['valid_to'] ?? null);
            if (($from !== '' && $from > $today) || ($to !== '' && $to < $today)) {
                continue;
            }
            $count++;
        }
        return $count;
    }

    /** Dnešek v místním čase serveru — v něm se zadává i platnost registrace. */
    private function today(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d');
    }
}
