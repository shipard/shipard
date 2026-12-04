<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Odkaz v hodnotě konektoru (#185 D102) — hodnota sloupce v
 * `SourceValue::$createValues` a v závislém řádku, která neříká id, ale
 * **na který záznam cíle sloupec odkazuje**. Id zná až převodník a přestavbu
 * zdroje dat nepřežije; odkaz ano.
 *
 * Dva tvary:
 *
 * - `{"ref": "@klíč"}` / `{"ref": "@sloupec:hodnota"}` — záznam cílové
 *   tabulky sloupce podle přirozeného klíče (gramatika reference výměnného
 *   formátu, hledá `ReferenceResolver`). Holé id dovolené není,
 * - `{"map": "<mapa>", "key": "<klíč>"}` — záznam, na který vede rozhodnutí
 *   položky jiné mapy téhož zdroje převodu.
 *
 * Jediné čtení tvaru: konstruktor {@see SourceValue}, pravidla obnovy
 * ({@see SourceReferenceRules}), vyhodnocení při čtení plánu převodu
 * i detail položky mapy jdou přes {@see parse()}.
 */
final readonly class ValueReference
{
    public const KIND_REF = 'ref';
    public const KIND_MAP = 'map';

    private function __construct(
        public string $kind,
        public ?string $ref = null,
        public ?string $map = null,
        public ?string $key = null,
    ) {
    }

    /**
     * @return self|null `null` = hodnota není odkaz (skalár nebo `null`)
     * @throws \InvalidArgumentException pole v jiném tvaru než odkaz
     */
    public static function parse(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $keys = array_keys($value);
        sort($keys);
        if ($keys === ['ref']) {
            $ref = $value['ref'];
            if (!is_string($ref) || !str_starts_with($ref, '@') || strlen($ref) < 2) {
                throw new \InvalidArgumentException("a reference needs 'ref' in the form '@key' or '@column:value' — a bare id does not survive a rebuild");
            }
            return new self(self::KIND_REF, ref: $ref);
        }
        if ($keys === ['key', 'map']) {
            $map = $value['map'];
            if (!is_string($map) || preg_match(MapDefinition::ID_PATTERN, $map) !== 1 || strlen($map) > MapDefinition::ID_MAX_LENGTH) {
                throw new \InvalidArgumentException("a reference needs 'map' to be the id of a map");
            }
            $key = $value['key'];
            if (!is_string($key) || $key === '' || mb_strlen($key) > SourceValue::KEY_MAX_LENGTH) {
                throw new \InvalidArgumentException("a reference needs 'key' of 1–" . SourceValue::KEY_MAX_LENGTH . ' characters');
            }
            return new self(self::KIND_MAP, map: $map, key: $key);
        }
        throw new \InvalidArgumentException("an array value must be a reference — {\"ref\": \"@…\"} or {\"map\": …, \"key\": …}");
    }

    /** Jde o odkaz přes rozhodnutí položky jiné mapy? */
    public function isMap(): bool
    {
        return $this->kind === self::KIND_MAP;
    }

    /**
     * Tvar, v jakém odkaz dal konektor — tak se ukládá.
     *
     * @return array{ref: string}|array{map: string, key: string}
     */
    public function toArray(): array
    {
        return $this->kind === self::KIND_REF
            ? ['ref' => (string) $this->ref]
            : ['map' => (string) $this->map, 'key' => (string) $this->key];
    }

    /** Odkaz pro hlášku vývojáři: `@klíč`, nebo `mapa:klíč`. */
    public function describe(): string
    {
        return $this->kind === self::KIND_REF ? (string) $this->ref : "{$this->map}:{$this->key}";
    }
}
