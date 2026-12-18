<?php
declare(strict_types=1);

namespace Shipard\Module\Core\Help;

use Shipard\Core\Module\AddonOffer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Server\DataSourceModules;

/**
 * Moduly zdroje dat pro nástroje nápovědy (#178 D13): které moduly jsou
 * ve zdroji dat aktivní a jak se jmenují. Stránka s hlavičkou `modules:`
 * platí, když jsou aktivní **všechny** uvedené moduly (U10) — jinak ji
 * asistent najde stejně, jen s poznámkou, který modul tu není.
 *
 * Stránka se neskrývá záměrně: stránka nezapnutého doplňku nese i návod,
 * jak ho zapnout, a chyběla by právě tam, kde se na zapnutí někdo ptá.
 *
 * Bez instance (testy, neurčitelné moduly — U11) nástroje nic neoznačují
 * a nápověda funguje jako bez modulů. Poznámky jsou česky jako ostatní
 * texty nástrojů nápovědy, název modulu tedy v `cs` (U13).
 */
final class HelpModuleScope
{
	/** Jazyk názvů modulů v poznámce — stejný jako texty nástrojů nápovědy. */
	private const string LANGUAGE = 'cs';

	/**
	 * @param array<string, true>             $active      id aktivních modulů včetně závislostí
	 * @param array<string, ModuleDefinition> $definitions definice všech dostupných modulů podle id
	 */
	private function __construct(
		private readonly array $active,
		private readonly array $definitions,
	) {}

	/**
	 * @param list<string>               $activeIds   aktivní moduly zdroje dat včetně tranzitivních závislostí
	 * @param iterable<ModuleDefinition> $definitions všechny dostupné moduly (i neaktivní — kvůli názvu a druhu)
	 */
	public static function fromModules(array $activeIds, iterable $definitions): self
	{
		$byId = [];
		foreach ($definitions as $definition) {
			$byId[$definition->id] = $definition;
		}
		return new self(array_fill_keys($activeIds, true), $byId);
	}

	/**
	 * Moduly zdroje dat z jeho adresáře — stejné zjišťování jako zbytek
	 * aplikace ({@see DataSourceModules}). Nelze-li je určit (nečitelný
	 * `main.json`, chyba resolveru), vrací null a důvod je ve varování
	 * logu z `DataSourceModules` — nástroje pak poznámky nepřidávají (U11).
	 */
	public static function forDataSource(DataSourceModules $modules, string $dsDir): ?self
	{
		$activeIds = $modules->activeIds($dsDir);
		if ($activeIds === null) {
			return null;
		}
		return self::fromModules($activeIds, $modules->definitions() ?? []);
	}

	/**
	 * Moduly z hlavičky stránky, které ve zdroji dat aktivní nejsou.
	 * Modul, který server vůbec nezná, se počítá jako neaktivní — nese
	 * jen své id a `kind` null. `managed` = doplněk, který se v aplikaci
	 * nenabízí (`"offer": "none"`, #216 D5) — zapíná ho správce serveru.
	 *
	 * @return list<array{id: string, name: string, kind: ?string, managed: bool}>
	 */
	public function inactiveModules(HelpPage $page): array
	{
		$inactive = [];
		foreach ($page->modules as $id) {
			if (isset($this->active[$id])) {
				continue;
			}
			$definition = $this->definitions[$id] ?? null;
			$inactive[] = [
				'id'   => $id,
				'name' => $definition?->localizedName(self::LANGUAGE) ?? $id,
				'kind' => $definition?->kind->value,
				'managed' => $definition?->offer === AddonOffer::None,
			];
		}
		return $inactive;
	}

	/**
	 * Položka výsledku nástroje doplněná o `inactiveModules` a poznámku na
	 * začátku `text` (U12). Stránka bez neaktivního modulu se vrací beze
	 * změny — klíč `inactiveModules` pak v položce vůbec není.
	 *
	 * @param array<string, mixed> $item
	 * @return array<string, mixed>
	 */
	public function annotate(array $item, HelpPage $page): array
	{
		$inactive = $this->inactiveModules($page);
		if ($inactive === []) {
			return $item;
		}

		$text = trim((string) ($item['text'] ?? ''));
		$item['text'] = self::note($inactive) . ($text === '' ? '' : "\n\n" . $text);
		$item['inactiveModules'] = $inactive;
		return $item;
	}

	/**
	 * Poznámka pro model: jeden řádek na modul. U doplňku i s tím, kdo
	 * a kde ho zapíná — administrátor na stránce Doplňky, nebo správce
	 * serveru u doplňku, který se v aplikaci nenabízí (#216 D5); u modulu
	 * jiného druhu jen konstatování — ten se ve zdroji dat zapnout nedá (U10).
	 *
	 * @param list<array{id: string, name: string, kind: ?string, managed?: bool}> $inactive
	 */
	public static function note(array $inactive): string
	{
		$lines = [];
		foreach ($inactive as $module) {
			$lines[] = match (true) {
				$module['kind'] !== ModuleKind::Addon->value
					=> "Modul **{$module['name']}** v tomto zdroji dat není.",
				$module['managed'] ?? false
					=> "Doplněk **{$module['name']}** v tomto zdroji dat zapnutý není — zapíná ho správce serveru, na stránce Doplňky se nenabízí.",
				default
					=> "Doplněk **{$module['name']}** v tomto zdroji dat zapnutý není — zapíná ho administrátor v Nastavení aplikace → Aplikace → Doplňky.",
			};
		}
		return implode("\n", $lines);
	}
}
