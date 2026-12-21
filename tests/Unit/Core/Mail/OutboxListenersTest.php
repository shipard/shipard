<?php

declare(strict_types=1);

namespace Shipard\Module\Test\OutboxListeners {
    use Shipard\Core\Database\DataSourceConnection;
    use Shipard\Core\Mail\MailSafetyResult;
    use Shipard\Core\Mail\OutboxOriginListener;

    abstract class FixtureListener implements OutboxOriginListener
    {
        public function outboxStateChanged(
            string $originRef,
            int $outboxId,
            string $state,
            \DateTimeImmutable $at,
            ?string $error = null,
            ?MailSafetyResult $safety = null,
        ): void {
        }
    }

    final class GoodListener extends FixtureListener
    {
        public function __construct(public readonly DataSourceConnection $db, public readonly ?string $extra = null)
        {
        }
    }

    final class NoConnectionListener extends FixtureListener
    {
        public function __construct()
        {
        }
    }

    final class NeedsMoreListener extends FixtureListener
    {
        public function __construct(DataSourceConnection $db, string $required)
        {
        }
    }

    final class NotAListener
    {
        public function __construct(DataSourceConnection $db)
        {
        }
    }
}

namespace Shipard\Tests\Unit\Core\Mail {
    use PHPUnit\Framework\TestCase;
    use Shipard\Core\Database\DataSourceConnection;
    use Shipard\Core\Mail\MailComposer;
    use Shipard\Core\Mail\MailOutboxService;
    use Shipard\Core\Mail\MailSafetyConfig;
    use Shipard\Core\Mail\OutboxListeners;
    use Shipard\Core\Mail\TransportResolver;
    use Shipard\Core\Module\ModuleDefinition;
    use Shipard\Core\Module\ModuleLoader;
    use Shipard\Core\Module\ModulePathResolver;
    use Shipard\Core\Settings\SettingsStore;
    use Shipard\Module\Core\Mail\Sent\SentMessageStore;
    use Shipard\Module\Test\OutboxListeners\GoodListener;
    use Shipard\Module\Test\OutboxListeners\NeedsMoreListener;
    use Shipard\Module\Test\OutboxListeners\NoConnectionListener;
    use Shipard\Module\Test\OutboxListeners\NotAListener;

    /**
     * Posluchači výsledku transportu deklarovaní moduly (`mailOutboxListeners`):
     * tvar deklarace, pravidla nad stromem modulů a registrace do služby.
     */
    class OutboxListenersTest extends TestCase
    {
        /** @param list<array<string, mixed>> $listeners */
        private function module(string $id, array $listeners): ModuleDefinition
        {
            return ModuleDefinition::fromArray(['id' => $id, 'name' => $id, 'mailOutboxListeners' => $listeners]);
        }

        private function service(): MailOutboxService
        {
            return new MailOutboxService(
                $this->createMock(DataSourceConnection::class),
                $this->createMock(TransportResolver::class),
                new MailComposer(null),
                $this->createMock(SettingsStore::class),
                MailSafetyConfig::failClosed('test'),
            );
        }

        /** @return array<string, object> */
        private function listenersOf(MailOutboxService $service): array
        {
            return (new \ReflectionProperty(MailOutboxService::class, 'originListeners'))->getValue($service);
        }

        public function testDeclarationIsParsed(): void
        {
            $module = $this->module('test.outboxListeners', [
                ['prefix' => 'fixture:', 'class' => GoodListener::class],
            ]);

            $this->assertSame([['prefix' => 'fixture:', 'class' => GoodListener::class]], $module->mailOutboxListeners);
            $this->assertSame([], $this->module('test.outboxListeners', [])->mailOutboxListeners);
        }

        /** @return iterable<string, array{mixed, string}> */
        public static function invalidDeclarations(): iterable
        {
            yield 'not a list' => [['prefix' => 'a:', 'class' => 'X'], 'mailOutboxListeners must be a JSON array'];
            yield 'not an object' => [['x'], 'mailOutboxListeners[0] must be an object'];
            yield 'missing prefix' => [[['class' => 'X']], 'mailOutboxListeners[0].prefix must be a non-empty string'];
            yield 'blank prefix' => [[['prefix' => ' ', 'class' => 'X']], 'mailOutboxListeners[0].prefix must be a non-empty string'];
            yield 'missing class' => [[['prefix' => 'a:']], "mailOutboxListeners[0] requires 'class'"];
            yield 'duplicate prefix' => [
                [['prefix' => 'a:', 'class' => 'X'], ['prefix' => 'a:', 'class' => 'Y']],
                "mailOutboxListeners has duplicate prefix 'a:'",
            ];
        }

        #[\PHPUnit\Framework\Attributes\DataProvider('invalidDeclarations')]
        public function testInvalidDeclarationIsRejected(mixed $listeners, string $message): void
        {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage($message);

            ModuleDefinition::fromArray(['id' => 'test.outboxListeners', 'name' => 'x', 'mailOutboxListeners' => $listeners]);
        }

        public function testClassRules(): void
        {
            $id = 'test.outboxListeners';

            $this->assertNull(OutboxListeners::problemOf($id, GoodListener::class));
            $this->assertSame(
                'is outside the module namespace Shipard\\Module\\Test\\OutboxListeners\\',
                OutboxListeners::problemOf($id, \Shipard\Module\Core\Mail\Sent\SentMessageOutboxListener::class),
            );
            $this->assertSame('does not exist', OutboxListeners::problemOf($id, 'Shipard\\Module\\Test\\OutboxListeners\\Missing'));
            $this->assertStringStartsWith('does not implement', (string) OutboxListeners::problemOf($id, NotAListener::class));
            $this->assertStringStartsWith('must take', (string) OutboxListeners::problemOf($id, NoConnectionListener::class));
            $this->assertStringStartsWith(
                'has a constructor with required arguments',
                (string) OutboxListeners::problemOf($id, NeedsMoreListener::class),
            );
        }

        public function testViolationsNameTheModuleAndASharedPrefix(): void
        {
            $violations = OutboxListeners::violations([
                $this->module('test.outboxListeners', [
                    ['prefix' => 'fixture:', 'class' => GoodListener::class],
                    ['prefix' => 'broken:', 'class' => NotAListener::class],
                ]),
                $this->module('test.other', [
                    ['prefix' => 'fixture:', 'class' => 'Shipard\\Module\\Test\\Other\\Missing'],
                ]),
            ]);

            $this->assertCount(3, $violations);
            $this->assertStringContainsString("Module 'test.other'", $violations[0]);
            $this->assertStringContainsString('does not exist', $violations[0]);
            $this->assertStringContainsString("Module 'test.outboxListeners': mailOutboxListeners prefix 'fixture:' is already declared by module 'test.other'", $violations[1]);
            $this->assertStringContainsString('does not implement', $violations[2]);
        }

        public function testRealModuleTreeHasNoViolations(): void
        {
            $definitions = array_values(ModuleLoader::loadAllModules(
                new ModulePathResolver([dirname(__DIR__, 4) . '/modules']),
            ));

            $this->assertSame([], OutboxListeners::violations($definitions));
        }

        public function testSentMailDeclaresItsListenerUnderItsOwnPrefix(): void
        {
            $mail = ModuleLoader::loadModule(dirname(__DIR__, 4) . '/modules/core/mail');

            // Prefix je v `module.jsonc` literál — musí sedět s konstantou,
            // pod kterou Odeslaná pošta zprávy do fronty zařazuje.
            $this->assertSame(
                [SentMessageStore::ORIGIN_REF_PREFIX],
                array_column($mail->mailOutboxListeners, 'prefix'),
            );
        }

        public function testRegisterBuildsListenersWithTheConnection(): void
        {
            $db = $this->createMock(DataSourceConnection::class);
            $service = $this->service();

            OutboxListeners::register($service, [
                $this->module('test.outboxListeners', [['prefix' => 'fixture:', 'class' => GoodListener::class]]),
                $this->module('test.silent', []),
            ], $db);

            $listeners = $this->listenersOf($service);
            $this->assertSame(['fixture:'], array_keys($listeners));
            $this->assertInstanceOf(GoodListener::class, $listeners['fixture:']);
            $this->assertSame($db, $listeners['fixture:']->db);
        }

        public function testRegisterFailsLoudlyOnABrokenDeclaration(): void
        {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("Module 'test.outboxListeners': mailOutboxListeners class");

            OutboxListeners::register($this->service(), [
                $this->module('test.outboxListeners', [['prefix' => 'fixture:', 'class' => NotAListener::class]]),
            ], $this->createMock(DataSourceConnection::class));
        }

        public function testSamePrefixInTwoActiveModulesIsAnError(): void
        {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage("prefix 'fixture:' is declared by more than one module");

            OutboxListeners::declared([
                $this->module('test.outboxListeners', [['prefix' => 'fixture:', 'class' => GoodListener::class]]),
                $this->module('test.other', [['prefix' => 'fixture:', 'class' => GoodListener::class]]),
            ]);
        }
    }
}
