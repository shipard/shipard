<?php

declare(strict_types=1);

namespace Shipard\Core\Database;

class ColumnDefinition
{
    private const ALLOWED_TYPES = [
        'tinyint', 'smallint', 'int', 'bigint',
        'varchar', 'text', 'mediumtext', 'longtext',
        'numeric', 'float',
        'date', 'datetime', 'time',
        'boolean', 'json',
        'enumInt', 'enumString',
        'encrypted_text',
        'mediumblob',
    ];

    /** Binární typ: bajty, ne text — do JSON odpovědi nesmí. */
    public const BINARY_TYPE = 'mediumblob';

    /** Typy, u kterých smí definice přetížit collation databáze. */
    private const COLLATABLE_TYPES = ['varchar', 'text', 'mediumtext', 'longtext'];

    /** Formát obsahu textového sloupce (#192 D5): Markdown. */
    public const FORMAT_MARKDOWN = 'markdown';

    /**
     * Markdown, který je zároveň šablonou Twig (#192 D16): značky `{{ … }}`,
     * `{% … %}` a `{# … #}` jsou pro Markdown atomy.
     */
    public const FORMAT_MARKDOWN_TEMPLATE = 'markdownTemplate';

    private const ALLOWED_FORMATS = [self::FORMAT_MARKDOWN, self::FORMAT_MARKDOWN_TEMPLATE];

    /** Typy, u kterých smí definice říct formát obsahu. */
    private const FORMATTABLE_TYPES = ['text', 'longtext'];

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $formLabel,
        public readonly string $type,
        public readonly ?int $length,
        public readonly ?int $precision,
        public readonly ?int $scale,
        public readonly bool $nullable,
        public readonly mixed $default,
        public readonly bool $autoIncrement,
        public readonly bool $primaryKey,
        public readonly ?string $group,
        public readonly ?string $collation,
        public readonly ?string $cfgItem,
        public readonly ?string $reference,
        public readonly bool $system,
        public readonly bool $sensitive = false,
        public readonly ?string $schema = null,
        public readonly ?string $format = null,
    ) {}

    public static function fromArray(array $data): self
    {
        if (!isset($data['id']) || !is_string($data['id']) || $data['id'] === '') {
            throw new \InvalidArgumentException('Column definition missing required field: id');
        }

        if (!isset($data['name']) || !is_string($data['name']) || $data['name'] === '') {
            throw new \InvalidArgumentException('Column definition missing required field: name');
        }

        if (!isset($data['type']) || !is_string($data['type'])) {
            throw new \InvalidArgumentException('Column definition missing required field: type');
        }

        if (!in_array($data['type'], self::ALLOWED_TYPES, true)) {
            throw new \InvalidArgumentException("Column definition has invalid type: '{$data['type']}'");
        }

        $type = $data['type'];

        if ($type === 'varchar' && (!isset($data['length']) || !is_int($data['length']))) {
            throw new \InvalidArgumentException("Column '{$data['id']}': type 'varchar' requires 'length'");
        }

        if ($type === 'numeric') {
            if (!isset($data['precision']) || !is_int($data['precision'])) {
                throw new \InvalidArgumentException("Column '{$data['id']}': type 'numeric' requires 'precision'");
            }
            if (!isset($data['scale']) || !is_int($data['scale'])) {
                throw new \InvalidArgumentException("Column '{$data['id']}': type 'numeric' requires 'scale'");
            }
        }

        if ($type === 'enumInt' && (!isset($data['cfgItem']) || !is_string($data['cfgItem']) || $data['cfgItem'] === '')) {
            throw new \InvalidArgumentException("Column '{$data['id']}': type 'enumInt' requires 'cfgItem'");
        }

        if ($type === 'enumString') {
            if (!isset($data['cfgItem']) || !is_string($data['cfgItem']) || $data['cfgItem'] === '') {
                throw new \InvalidArgumentException("Column '{$data['id']}': type 'enumString' requires 'cfgItem'");
            }
            if (!isset($data['length']) || !is_int($data['length'])) {
                throw new \InvalidArgumentException("Column '{$data['id']}': type 'enumString' requires 'length'");
            }
        }

        // Collation sloupce přetěžuje collation databáze — jen u textových
        // typů (enumString je vždy ascii, jinde nemá význam). Hodnota jde
        // do DDL beze změny, proto jen název collation `<znaková sada>_<…>`.
        $collation = $data['collation'] ?? null;
        if ($collation !== null) {
            if (!in_array($type, self::COLLATABLE_TYPES, true)) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': attribute 'collation' is allowed only for types "
                    . implode(', ', self::COLLATABLE_TYPES) . ", got '{$type}'",
                );
            }
            if (!is_string($collation) || preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/', $collation) !== 1) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': attribute 'collation' must be a collation name like 'utf8mb4_bin'",
                );
            }
        }

        // Binární sloupec (#177 U39): bajty by generické cesty (CRUD, meta,
        // formulář) poslaly do `json_encode`, který na nich selže. Proto musí
        // být `sensitive` výslovně — čtení i zápis jdou jen vlastní službou.
        if ($type === self::BINARY_TYPE) {
            if (($data['sensitive'] ?? false) !== true) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': type '" . self::BINARY_TYPE . "' requires 'sensitive': true",
                );
            }
            if (($data['default'] ?? null) !== null) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': type '" . self::BINARY_TYPE . "' cannot have a default value",
                );
            }
        }

        // Strukturované pole (#74): `schema` ukazuje na cfgItem s definicí
        // vnořených polí. Jen nad `json` — na jiném typu by slibovalo
        // validaci a formulář, které nikde nevzniknou.
        $schema = isset($data['schema']) && is_string($data['schema']) && $data['schema'] !== ''
            ? $data['schema']
            : null;
        if ($schema !== null && $type !== 'json') {
            throw new \InvalidArgumentException(
                "Column '{$data['id']}': attribute 'schema' is allowed only for type 'json', got '{$type}'",
            );
        }

        // Formát obsahu (#192 D5): říká, že text sloupce je Markdown —
        // formulář pro něj dá editor a detail ho vykreslí. Jen u dlouhého
        // textu; jinde by sliboval editor, který se do pole nevejde.
        $format = $data['format'] ?? null;
        if ($format !== null) {
            if (!in_array($type, self::FORMATTABLE_TYPES, true)) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': attribute 'format' is allowed only for types "
                    . implode(', ', self::FORMATTABLE_TYPES) . ", got '{$type}'",
                );
            }
            if (!is_string($format) || !in_array($format, self::ALLOWED_FORMATS, true)) {
                throw new \InvalidArgumentException(
                    "Column '{$data['id']}': attribute 'format' must be one of "
                    . implode(', ', self::ALLOWED_FORMATS),
                );
            }
        }

        return new self(
            id: $data['id'],
            name: $data['name'],
            formLabel: isset($data['formLabel']) && is_string($data['formLabel']) && $data['formLabel'] !== ''
                ? $data['formLabel']
                : null,
            type: $type,
            length: $data['length'] ?? null,
            precision: $data['precision'] ?? null,
            scale: $data['scale'] ?? null,
            nullable: $data['nullable'] ?? false,
            default: $data['default'] ?? null,
            autoIncrement: $data['autoIncrement'] ?? false,
            primaryKey: $data['primaryKey'] ?? false,
            group: $data['group'] ?? null,
            collation: $collation,
            cfgItem: $data['cfgItem'] ?? null,
            reference: isset($data['reference']) && is_string($data['reference']) && $data['reference'] !== ''
                ? $data['reference']
                : null,
            system: (bool) ($data['system'] ?? false),
            sensitive: (bool) ($data['sensitive'] ?? false)
                || $type === SchemaIntrospector::ENCRYPTED_COLUMN_TYPE,
            schema: $schema,
            format: $format,
        );
    }
}
