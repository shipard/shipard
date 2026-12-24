<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Konfigurace DPH pro testy daňových skupin (#223): Česko se dvěma
 * základními skupinami a nabídkou kódů, Slovensko jen jako země číselníku
 * bez konfigurace DPH.
 */
trait VatGroupsConfig
{
    /**
     * @param array<string, mixed> $extra další cfgItemy (id → obsah)
     * @param array<string, array<string, mixed>> $extraGroups základní skupiny navíc, za dvěma výchozími
     */
    private function vatGroupsConfig(array $extra = [], array $extraGroups = []): ConfigRuntime
    {
        $output = ['category' => 'standard', 'direction' => 'output', 'place' => 'domestic'];
        $items = $extra + [
            'world.base.countries' => ['cz' => ['name' => 'Česko'], 'sk' => ['name' => 'Slovensko']],
            'world.vat.cz' => [
                'vatCodes' => [
                    'cz-120' => ['name' => 'Základní'] + $output,
                    'cz-121' => ['name' => 'Snížená'] + $output,
                    'cz-311' => ['name' => 'Druhá snížená'] + $output,
                    'cz-124' => ['name' => 'Osvobozeno s nárokem na odpočet'] + $output,
                    // Vstup a přenesení daňové povinnosti skupina nést nesmí.
                    'cz-220' => ['name' => 'Vstup', 'category' => 'standard', 'direction' => 'input', 'place' => 'domestic'],
                    'cz-150' => ['name' => 'Přenesení', 'reverseCharge' => true] + $output,
                    'cz-000' => ['name' => 'Mimo DPH', 'category' => 'outOfScope'],
                ],
                'vatPercents' => [
                    ['code' => 'cz-120', 'from' => '2013-01-01', 'to' => '0000-00-00', 'value' => 21.0],
                    ['code' => 'cz-121', 'from' => '2013-01-01', 'to' => '2014-12-31', 'value' => 15.0],
                    ['code' => 'cz-121', 'from' => '2024-01-01', 'to' => '0000-00-00', 'value' => 12.0],
                    ['code' => 'cz-311', 'from' => '2015-01-01', 'to' => '2023-12-31', 'value' => 10.0],
                    ['code' => 'cz-124', 'from' => '0000-00-00', 'to' => '0000-00-00', 'value' => 0.0],
                    ['code' => 'cz-000', 'from' => '0000-00-00', 'to' => '0000-00-00', 'value' => 0.0],
                ],
                'itemVatGroups' => [
                    'standard' => ['name' => 'Základní', 'codes' => [['code' => 'cz-120']]],
                    'reduced'  => ['name' => 'Snížená', 'codes' => [
                        ['code' => 'cz-121', 'validTo' => '2014-12-31'],
                        ['code' => 'cz-121', 'validFrom' => '2024-01-01'],
                    ]],
                ] + $extraGroups,
            ],
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $items[$id] ?? null);
        return $config;
    }
}
