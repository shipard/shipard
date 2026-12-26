<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Anglické věty konzole ke kódům pravidel doplňků ({@see AddonRuleException}).
 *
 * Jedno místo pro `shpd-ds ds-module` i pro kontrolu datové sady před
 * nahráním (`dataset-seed`, #224 U2) — obě cesty odmítají zapnutí týmiž
 * pravidly ({@see DataSourceAddons}), proto i týmiž slovy. Stránka Doplňky
 * má vlastní texty v jazyce rozhraní.
 */
final class AddonRuleMessages
{
    private function __construct()
    {
    }

    /** @param string $action {@see AddonPlan::ENABLE} / `DISABLE` / `FINISH` */
    public static function of(string $action, AddonRuleException $e): string
    {
        $id = $e->moduleId;
        return match ($e->rule) {
            AddonRuleException::NOT_FOUND => "Module '{$id}' not found in any module root.",
            AddonRuleException::NOT_OFFERED => "Module '{$id}' is managed by the server operator — it cannot be changed from the application. Use the console: shpd-ds ds-module.",
            AddonRuleException::INSTALL_MODULE => $action === AddonPlan::ENABLE
                ? "'{$id}' is an install module — it defines the data source and cannot be enabled as an add-on."
                : "'{$id}' is an install module — it defines the data source and cannot be disabled.",
            AddonRuleException::CORE_MODULE => "'{$id}' is a core module — core modules come with the install module and are not enabled separately. Only add-ons (kind: addon) and modules from extra roots can be enabled.",
            AddonRuleException::NOT_ALLOWED => "Module '{$id}' is not allowed for this data source by the server module policy — ask the server administrator (shpd-server module-policy allow).",
            AddonRuleException::MISSING_PREREQUISITE => sprintf(
                "Module '%s' requires modules that this data source does not have: %s — add-ons cannot bring core modules in.",
                $id,
                implode(', ', $e->prerequisites),
            ),
            AddonRuleException::WOULD_NOT_RESOLVE => sprintf(
                "Module '%s' cannot be enabled — the module list would not resolve: %s",
                $id,
                implode('; ', $e->messages),
            ),
            AddonRuleException::NOT_DIRECT => sprintf(
                "Module '%s' is not enabled directly — it is active as a dependency of %s and cannot be disabled.",
                $id,
                implode(', ', $e->requiredBy),
            ),
            AddonRuleException::NOT_ENABLED => "Module '{$id}' is not enabled in this data source (not listed in config/main.json modules).",
            AddonRuleException::REQUIRED_BY => sprintf(
                "Module '%s' cannot be disabled — it would stay active, it is required by: %s.",
                $id,
                implode(', ', $e->requiredBy),
            ),
            default => $e->getMessage(),
        };
    }
}
