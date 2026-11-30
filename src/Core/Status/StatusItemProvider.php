<?php

declare(strict_types=1);

namespace Shipard\Core\Status;

/**
 * Poskytovatel položek stavového řádku (#128 D6): modul jím říká, v jakém
 * stavu je prostředí, zdroj dat nebo jeho vlastní agenda. Registrace přes
 * `statusItems` v `module.jsonc` (ConfigCompiler → cfgItem
 * `core.status.providers`), instance staví {@see StatusItemRegistry}
 * bezparametrickým konstruktorem, sběr řídí {@see StatusItemCollector}.
 *
 * Do řádku patří **stav**, ne věc k vyřízení (ta má badge sekce a Přehled)
 * ani potvrzení akce (toast) — a jen odchylka od klidného stavu: poskytovatel
 * v klidu vrací prázdný seznam (D3, D5). Volá se s každým pollingem
 * přihlášeného uživatele, proto má být levný.
 */
interface StatusItemProvider
{
    /**
     * Položky poskytovatele pro tento zdroj dat a uživatele. Výjimka =
     * poskytovatel se vynechá, ostatní položky zůstanou.
     *
     * @return list<StatusItem>
     */
    public function collect(StatusContext $context): array;
}
