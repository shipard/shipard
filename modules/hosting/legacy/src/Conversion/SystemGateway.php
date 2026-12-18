<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

/**
 * Sekce `gateway` převodu systému v číselníku `hosting.legacy.systems`
 * (#191 D41): údaje brány zdrojového systému, ze kterých se skládají
 * příkazy propojení ({@see ConnectionCommands}).
 *
 *   {"user": "<účet brány na zdrojovém serveru>", "port": <port SSH>,
 *    "script": "<absolutní cesta ke skriptu brány>",
 *    "register": "<příkaz registrace zdroje se zástupcem {sourceId}>"}
 *
 * Co platí jen pro jeden systém (účet, cesty, registrační adaptér), je
 * tady, ne v PHP. Všechny hodnoty jdou do příkazů pro shell bez uvozovek,
 * proto smí nést jen bezpečné znaky — bez mezer (kromě oddělení slov
 * šablony `register`), uvozovek a znaků shellu.
 */
final readonly class SystemGateway
{
    /** Zástupce ID zdroje dat ve zdrojovém systému v šabloně `register`. */
    public const string SOURCE_ID_PLACEHOLDER = '{sourceId}';

    /** Jméno účtu, jak ho přijme `useradd`. */
    public const string USER_PATTERN = '/^[a-z_][a-z0-9_-]{0,31}\z/';

    /** Absolutní cesta ze znaků, které shell nevykládá. */
    public const string PATH_PATTERN = '#^/[A-Za-z0-9._/+-]+\z#';

    /** Slovo šablony `register` za cestou příkazu (podpříkaz, volba). */
    private const string WORD_PATTERN = '#^[A-Za-z0-9._=/+-]+\z#';

    private const array KEYS = ['user', 'port', 'script', 'register'];

    private function __construct(
        public string $user,
        public int $port,
        public string $script,
        public string $register,
    ) {
    }

    /**
     * @throws \UnexpectedValueException sekce mimo tvar
     */
    public static function fromArray(string $system, mixed $data): self
    {
        $fail = static fn (string $problem): \UnexpectedValueException => new \UnexpectedValueException(
            "Legacy system '{$system}': conversion.gateway {$problem}",
        );
        if (!is_array($data) || array_is_list($data)) {
            throw $fail('must be an object');
        }
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw $fail("has an unknown key '{$key}'");
            }
        }
        $user = $data['user'] ?? null;
        if (!is_string($user) || preg_match(self::USER_PATTERN, $user) !== 1) {
            throw $fail('user must be an account name');
        }
        $port = $data['port'] ?? null;
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw $fail('port must be an integer from 1 to 65535');
        }
        $script = $data['script'] ?? null;
        if (!is_string($script) || preg_match(self::PATH_PATTERN, $script) !== 1) {
            throw $fail('script must be an absolute path without spaces and quotes');
        }
        $register = $data['register'] ?? null;
        if (!is_string($register) || !self::isRegisterTemplate($register)) {
            throw $fail(
                'register must be a command of an absolute path and plain words with exactly one '
                . self::SOURCE_ID_PLACEHOLDER,
            );
        }
        return new self($user, $port, $script, $register);
    }

    /**
     * Příkaz registrace zdroje dat s dosazeným ID. Tvar ID hlídá volající
     * ({@see ConnectionCommands}) — sem jde jen hodnota, která jím prošla.
     */
    public function registerFor(string $sourceId): string
    {
        return str_replace(self::SOURCE_ID_PLACEHOLDER, $sourceId, $this->register);
    }

    /**
     * Slova oddělená jednou mezerou: první absolutní cesta příkazu, další
     * prostá slova nebo zástupce — ten právě jednou a jen jako celé slovo.
     */
    private static function isRegisterTemplate(string $template): bool
    {
        $words = explode(' ', $template);
        if (preg_match(self::PATH_PATTERN, $words[0]) !== 1) {
            return false;
        }
        $placeholders = 0;
        foreach (array_slice($words, 1) as $word) {
            if ($word === self::SOURCE_ID_PLACEHOLDER) {
                $placeholders++;
            } elseif (preg_match(self::WORD_PATTERN, $word) !== 1) {
                return false;
            }
        }
        return $placeholders === 1;
    }
}
