<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

use Shipard\Core\Logging\ErrorLogger;

/**
 * Volání operace miniaplikace s izolací (#184 U4) — jediné místo, kde se
 * volá třída vlastních endpointů. Cokoli z ní vyletí (chybějící třída,
 * výjimka z `operations()` / `run()`, výsledek, který nejde poslat jako
 * JSON), se zaloguje a volající dostane {@see MiniAppOutcome::FAILED}:
 * odpověď je 500 bez podrobností a zbytek aplikace běží dál. Chyba vstupu
 * ({@see MiniAppInputException}) selháním není.
 */
final class MiniAppRunner
{
    /** Tvar jména operace — stejný jako id miniaplikace. */
    public const string OPERATION_PATTERN = '/^[a-z][a-zA-Z0-9]*$/';

    public const array METHODS = ['GET', 'POST'];

    public function __construct(private readonly MiniAppRegistry $registry)
    {
    }

    /**
     * @param 'GET'|'POST' $method metoda požadavku
     * @param array<string, mixed> $input query parametry, nebo JSON tělo
     */
    public function run(
        MiniAppDeclaration $declaration,
        string $operation,
        string $method,
        array $input,
        MiniAppContext $ctx,
    ): MiniAppOutcome {
        try {
            $api = $this->registry->createApi($declaration);
            if ($api === null) {
                return MiniAppOutcome::operationNotFound();
            }

            $declared = self::methodOf($declaration, $api->operations(), $operation);
            if ($declared === null) {
                return MiniAppOutcome::operationNotFound();
            }
            if ($declared !== $method) {
                return MiniAppOutcome::methodNotAllowed($declared);
            }

            $data = $api->run($operation, $input, $ctx);
            if (!is_array($data)) {
                throw new \UnexpectedValueException(
                    "Mini app '{$declaration->id}': operation '{$operation}' must return an array",
                );
            }
            // Výsledek mimo kontrakt (zdroj, nekonečno, neplatné UTF-8) má
            // skončit tady, ne až při odesílání odpovědi.
            json_encode($data, JSON_THROW_ON_ERROR);

            return MiniAppOutcome::ok($data);
        } catch (MiniAppInputException $e) {
            return MiniAppOutcome::invalid($e->details);
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, "Mini app operation failed: {$declaration->id} / {$operation}");

            return MiniAppOutcome::failed();
        }
    }

    /**
     * Metoda, kterou třída operaci deklaruje; `null` = operaci nezná.
     *
     * @param mixed $operations co vrátila `operations()`
     * @throws \UnexpectedValueException výčet operací mimo kontrakt
     */
    private static function methodOf(MiniAppDeclaration $declaration, mixed $operations, string $operation): ?string
    {
        if (!is_array($operations)) {
            throw new \UnexpectedValueException("Mini app '{$declaration->id}': operations() must return an array");
        }
        foreach ($operations as $name => $method) {
            if (!is_string($name) || preg_match(self::OPERATION_PATTERN, $name) !== 1
                || !in_array($method, self::METHODS, true)
            ) {
                throw new \UnexpectedValueException(
                    "Mini app '{$declaration->id}': operations() must map operation names to GET or POST",
                );
            }
        }
        return $operations[$operation] ?? null;
    }
}
