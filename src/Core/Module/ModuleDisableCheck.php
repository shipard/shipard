<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Kontrola před vypnutím modulu (`disableChecks` v `module.jsonc`, #178 D10,
 * U4) — modul sám řekne, co by vypnutím zůstalo viset: rozpracovaná data,
 * která jeho periodické úlohy už nedokončí, nebo agenda, která přestane
 * běžet.
 *
 * Kontroly běží pro každý modul, který vypnutím **přestane být aktivní**
 * (i pro závislost, která zhasne s vypínaným doplňkem), na stránce Doplňky
 * i v `shpd-ds ds-module disable`. Proto platí:
 *
 *  - kontrola jen čte — nic neopravuje ani nemění;
 *  - nález je buď **blok** (vypnout nejde; v konzoli ho přebije `--force`,
 *    v aplikaci nic), nebo **varování** (uživatel ho potvrdí);
 *  - texty nálezů jsou z katalogu modulu v jazyce kontextu
 *    ({@see ModuleDisableCheckContext::$config} je už lokalizovaná
 *    konfigurace), v CLI anglicky;
 *  - třída jde vytvořit bez argumentů konstruktoru, vše dostane v kontextu.
 *
 * Výjimka z `check()` je **blokující nález** „kontrolu nešlo provést“
 * (fail-closed) — neznámý stav není důvod modul vypnout.
 */
interface ModuleDisableCheck
{
    /** @return list<ModuleDisableFinding> prázdné = nic nebrání */
    public function check(ModuleDisableCheckContext $context): array;
}
