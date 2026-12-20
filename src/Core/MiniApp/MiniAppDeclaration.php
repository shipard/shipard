<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

/**
 * Deklarace miniaplikace, jak ji nese cfgItem `core.miniApps` (#184 U3) —
 * `miniApps` aktivních modulů zdroje dat. Id je jedno slovo jedinečné napříč
 * moduly: je v adrese `/app/<id>/` a v návratu z přihlášení `?app=<id>`
 * (U2). Název je v jazyce konfigurace, ze které deklarace pochází.
 */
final readonly class MiniAppDeclaration
{
    /** Tvar id miniaplikace (U2). */
    public const string ID_PATTERN = '/^[a-z][a-zA-Z0-9]*$/';

    /**
     * Id, která miniaplikace mít nesmí: adresáře sestavené aplikace
     * v `public/app/` — adresa `/app/<id>/` by vedla do nich.
     *
     * @var list<string>
     */
    public const array RESERVED_IDS = ['assets', 'icons'];

    public function __construct(
        public string $id,
        public string $name,
        public string $component,
        public string $module = '',
        public ?string $icon = null,
        public ?string $api = null,
        public bool $adminOnly = false,
        public ?string $navSection = null,
        public int $navOrder = 1000,
    ) {
    }

    /** Je `$id` použitelné id miniaplikace (tvar a rezervovaná id)? */
    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && !in_array($id, self::RESERVED_IDS, true);
    }

    /**
     * Deklarace z položky cfgItemu; `null` = položka není použitelná
     * (neplatné id, chybí klíč komponenty) a registr ji přeskočí.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $id, array $data): ?self
    {
        $component = $data['component'] ?? null;
        if (!self::isValidId($id) || !is_string($component) || $component === '') {
            return null;
        }

        $name = $data['name'] ?? null;
        $icon = $data['icon'] ?? null;
        $api = $data['api'] ?? null;
        $navSection = $data['navSection'] ?? null;

        return new self(
            id: $id,
            name: is_string($name) && $name !== '' ? $name : $id,
            component: $component,
            module: is_string($data['module'] ?? null) ? $data['module'] : '',
            icon: is_string($icon) && $icon !== '' ? $icon : null,
            api: is_string($api) && $api !== '' ? $api : null,
            adminOnly: ($data['adminOnly'] ?? false) === true,
            navSection: is_string($navSection) && $navSection !== '' ? $navSection : null,
            navOrder: is_int($data['navOrder'] ?? null) ? $data['navOrder'] : 1000,
        );
    }

    /**
     * Položka seznamu miniaplikací pro klienta (`GET /_ui/mini-apps`).
     *
     * @return array{id: string, name: string, icon: ?string, component: string}
     */
    public function toListItem(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'icon' => $this->icon,
            'component' => $this->component,
        ];
    }
}
