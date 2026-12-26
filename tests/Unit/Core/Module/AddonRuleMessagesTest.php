<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\AddonPlan;
use Shipard\Core\Module\AddonRuleException;
use Shipard\Core\Module\AddonRuleMessages;

/**
 * Věty konzole ke kódům pravidel doplňků — jedno místo pro `ds-module`
 * i kontrolu datové sady (#224 U2). Znění, které vypisuje `ds-module`,
 * hlídá dál `DsModuleCommandTest`.
 */
class AddonRuleMessagesTest extends TestCase
{
    public function testEveryRuleOfEnablingHasItsOwnSentence(): void
    {
        $generic = static fn (string $rule): string => "Module 'shop.pos': rule '{$rule}'";

        foreach ([
            AddonRuleException::NOT_FOUND,
            AddonRuleException::NOT_OFFERED,
            AddonRuleException::INSTALL_MODULE,
            AddonRuleException::CORE_MODULE,
            AddonRuleException::NOT_ALLOWED,
            AddonRuleException::MISSING_PREREQUISITE,
            AddonRuleException::WOULD_NOT_RESOLVE,
        ] as $rule) {
            $sentence = AddonRuleMessages::of(AddonPlan::ENABLE, new AddonRuleException($rule, 'shop.pos'));
            $this->assertNotSame($generic($rule), $sentence, $rule);
            $this->assertStringContainsString('shop.pos', $sentence, $rule);
        }
    }

    public function testSentencesCarryTheDetailsOfTheRule(): void
    {
        $this->assertSame(
            "Module 'shop.pos' requires modules that this data source does not have: core.a, core.b — add-ons cannot bring core modules in.",
            AddonRuleMessages::of(AddonPlan::ENABLE, new AddonRuleException(
                AddonRuleException::MISSING_PREREQUISITE, 'shop.pos', prerequisites: ['core.a', 'core.b'],
            )),
        );
        $this->assertSame(
            "Module 'shop.pos' cannot be enabled — the module list would not resolve: Module 'x.y' not found; cycle",
            AddonRuleMessages::of(AddonPlan::ENABLE, new AddonRuleException(
                AddonRuleException::WOULD_NOT_RESOLVE, 'shop.pos', messages: ["Module 'x.y' not found", 'cycle'],
            )),
        );
        $this->assertStringContainsString(
            'cannot be disabled',
            AddonRuleMessages::of(AddonPlan::DISABLE, new AddonRuleException(AddonRuleException::INSTALL_MODULE, 'install.base')),
        );
    }
}
