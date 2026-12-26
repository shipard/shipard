<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset\E2e;

use Shipard\Module\Core\Exchange\Dataset\Verify\CheckResult;

/**
 * Průchod v prohlížeči, který nabízí sekce datové sady (#224 U18) —
 * **nepovinné** rozšíření bodu `datasetSections`: třída sekce
 * ({@see \Shipard\Module\Core\Exchange\Dataset\DatasetSection}) ho
 * implementuje navíc. `shpd-ds dataset-e2e` pak sadu se soubory této sekce
 * projde jejím scénářem místo průchodu karet návrhů a výsledek ověří jejím
 * ověřením místo `dataset-verify`.
 *
 * Jádro o obsahu průchodu nic neví: zná jméno souboru scénáře a dostane
 * zpět kontroly ve tvaru `dataset-verify` ({@see CheckResult}), takže report
 * i úloha dashboardu je čtou stejně. Výběr průchodu pro sadu dělá jen
 * {@see WalkthroughSelector}.
 */
interface DatasetWalkthrough
{
    /**
     * Soubor scénáře Playwright Test v `tests/e2e/` — jen jméno souboru ve
     * tvaru {@see Walkthrough::SPEC_PATTERN} (`pos-walkthrough.spec.mjs`).
     * Že v checkoutu existuje, hlídá
     * {@see \Shipard\Module\Core\Exchange\Dataset\DatasetSectionRules}.
     */
    public function specFile(): string;

    /**
     * Ověření na serveru po průchodu: porovná, co scénář zapsal, že provedl
     * (`walkthrough.json` → `performed`), se stavem zdroje dat. Jen čte.
     * Výjimka = ověření odmítnuto (nález běhu), ne pád příkazu.
     *
     * @param array<string, mixed> $performed
     * @return list<CheckResult>
     */
    public function verify(WalkthroughVerifyContext $context, array $performed): array;
}
