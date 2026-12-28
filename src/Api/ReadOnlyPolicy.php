<?php
declare(strict_types=1);

namespace Shipard\Api;

/**
 * Klasifikace rout pro DS ve stavu `read_only` (#56 fáze 2, R1).
 *
 * Centrální tabulka klíčovaná (controller, action) — ne flag na `Route`,
 * Router je ručně psaný if-chain s desítkami konstrukcí. Klasifikuje se
 * **per routa, ne per HTTP metoda** (D7): SSE chat je GET a spouští LLM,
 * login je POST a fungovat musí.
 *
 * **Fail-closed:** controller nebo akce mimo tabulku = `Deny403`. Nová
 * routa přidaná bez rozmyslu je v read-only zavřená, dokud ji někdo vědomě
 * nepovolí sem. Zdroj pravdy o akcích je `Router`.
 */
final class ReadOnlyPolicy
{
	/** Zástupný klíč: verdikt pro všechny akce controlleru. */
	private const string ANY = '*';

	/**
	 * controller → (action | '*') → verdikt. Chybějící akce = Deny403.
	 *
	 * @var array<string, array<string, ReadOnlyVerdict>>
	 */
	private const array TABLE = [
		// Přihlášení, refresh, logout, OIDC — read-only DS se musí dát otevřít.
		'auth'     => [self::ANY => ReadOnlyVerdict::Allow],
		// Samoobsluha účtu (heslo, sessions, pozvánky) — uživatelská data,
		// ne účetní; klient „jen kouká" si musí umět spravovat přístup.
		'password' => [self::ANY => ReadOnlyVerdict::Allow],

		'app' => [
			'info'        => ReadOnlyVerdict::Allow,
			'manifest'    => ReadOnlyVerdict::Allow,
			'brandingGet' => ReadOnlyVerdict::Allow,
			'avatarGet'   => ReadOnlyVerdict::Allow,
			// brandingUpload/Delete, avatarUpload/Delete → default 403
		],

		'meta'    => [self::ANY => ReadOnlyVerdict::Allow],
		'openapi' => [self::ANY => ReadOnlyVerdict::Allow],
		'dsAbout' => [self::ANY => ReadOnlyVerdict::Allow],
		// Přehled firmy jen čte (saldokonto, výpisy, reporty) — na read-only DS má smysl.
		'overview' => [self::ANY => ReadOnlyVerdict::Allow],
		// Položky stavového řádku (#128 D6) jen čtou — a bez povolení by se
		// štítek „Jen ke čtení“ ve zdroji dat jen ke čtení nikdy neukázal.
		'statusItems' => [
			'index' => ReadOnlyVerdict::Allow,
		],

		// Stránky modulů (#194) jen čtou — akce z nich jdou přes endpoint akcí
		// záznamu, který zdroj dat jen ke čtení odmítá sám.
		'pages' => [
			'show' => ReadOnlyVerdict::Allow,
			'card' => ReadOnlyVerdict::Allow,
		],

		// Miniaplikace (#184 U4): seznam a operace čtení (GET) ano, operace
		// zápisu (POST, akce `write`) ne — ve zdroji dat jen ke čtení neprojde
		// nikdy, bez ohledu na to, co třída miniaplikace dělá.
		'miniApps' => [
			'index' => ReadOnlyVerdict::Allow,
			'read'  => ReadOnlyVerdict::Allow,
			// write → 403
		],

		'ui' => [
			'navigation' => ReadOnlyVerdict::Allow,
		],
		'settings' => [
			'navigation'        => ReadOnlyVerdict::Allow,
			'accountNavigation' => ReadOnlyVerdict::Allow,
			'page'              => ReadOnlyVerdict::Allow,
			// savePage → 403
		],
		'dashboard' => [
			'index'         => ReadOnlyVerdict::Allow,
			'sectionBadges' => ReadOnlyVerdict::Allow,
			// summary spouští LLM → 403 (D5)
		],

		'crud' => [
			'list'            => ReadOnlyVerdict::Allow,
			'show'            => ReadOnlyVerdict::Allow,
			'docStateOptions' => ReadOnlyVerdict::Allow,
			// create/update/patch/delete → 403
		],
		'viewer' => [self::ANY => ReadOnlyVerdict::Allow],
		'form' => [
			'meta'     => ReadOnlyVerdict::Allow,
			// Sloupce + řádky sub-tabulky (issue #53) — čtení, bez ní by tab
			// Řádky / Adresy na read-only DS zůstal prázdný.
			'subtable' => ReadOnlyVerdict::Allow,
			// Skupiny příloh pro panel náhledu ve formuláři (#202 U8) — čtení.
			'attachmentPreview' => ReadOnlyVerdict::Allow,
			// save, recalculate, subtableMove, subtableDelete → 403
		],
		'lookup' => [self::ANY => ReadOnlyVerdict::Allow],
		'attachment' => [
			'download'  => ReadOnlyVerdict::Allow,
			'thumbnail' => ReadOnlyVerdict::Allow,
			'list'      => ReadOnlyVerdict::Allow,
			// upload/patch/delete/restore → 403
		],
		// Reporty v read-only fungují (D7).
		'reports' => [self::ANY => ReadOnlyVerdict::Allow],
		// Zařízení (#177): bez výzvy a `self` by se zařízení v režimu jen pro
		// čtení neověřilo vůbec (výzva i poslední kontakt jsou provozní
		// stopa, ne data zdroje dat).
		'devices' => [
			'challenge' => ReadOnlyVerdict::Allow,
			'self'      => ReadOnlyVerdict::Allow,
			// Katalog profilů tiskáren je konfigurace, nic nemění.
			'printerProfiles' => ReadOnlyVerdict::Allow,
			// register, peripherals → 403: zakládají a mění záznamy
		],
		// Tisk = čtení záznamu (#90 D21); návrh odeslání nic nemění.
		'prints' => [
			'run'           => ReadOnlyVerdict::Allow,
			'sendDraft'     => ReadOnlyVerdict::Allow,
			'textVariables' => ReadOnlyVerdict::Allow,
			// send → 403: odeslání vytváří zprávu a řádek fronty (D38)
		],
		// Tiskové úlohy (#177 U38): znovu načíst hotovou úlohu nic nemění.
		'printJobs' => [
			'get' => ReadOnlyVerdict::Allow,
			// create, result → 403: zakládají úlohu a zapisují výsledek
		],
		'alerts' => [
			'registry' => ReadOnlyVerdict::Allow,
			// runDue, runCheck → 403
		],
		'setup' => [
			'checklist' => ReadOnlyVerdict::Allow,
			// ostatní setup akce fail-closed — read-only povaha neověřena
		],
		'contentTags' => [
			'overview' => ReadOnlyVerdict::Allow,
			'tagItems' => ReadOnlyVerdict::Allow,
			// materialize → 403
		],
		// Akce mají tvar `validate|preview|apply` nebo `person:apply`,
		// `item:preview`, `bank:validate` — matchuje se suffix za dvojtečkou.
		'exchange' => [
			'validate' => ReadOnlyVerdict::Allow,
			'preview'  => ReadOnlyVerdict::Allow,
			// Interpretace dokladu bez uložení (#166 D55) — jen čte.
			'interpret' => ReadOnlyVerdict::Allow,
			// apply → 403
		],
		'personsRegistry' => [
			'search'      => ReadOnlyVerdict::Allow,
			'fetchPerson' => ReadOnlyVerdict::Allow,
			// import → 403
		],

		// Příchozí pošta (D4): read_only poštu nepřijímá, router frontuje.
		'mail' => [
			'receiveIncoming' => ReadOnlyVerdict::Deny503,
			// Nabídka adres odesílatele — čtení.
			'senderAddresses' => ReadOnlyVerdict::Allow,
			// importMessage, uploadMessages, setSenderPassword,
			// archiveInformational, restoreArchived (Archivovat vše / Vrátit
			// v Ostatních) → 403
		],
		// Odeslaná pošta: Odeslat znovu (nový průchod frontou) i import
		// ze starého systému jsou zápis → 403.
		'sentMessages' => [],
		// Akce nad analyzovanou zprávou — uživatelské akce nad návrhem
		// dokumentu 403, preview je GET bez zápisu. (Strojové callbacky
		// analyzeru s 503 zanikly s pull protokolem, #85 D20.)
		'analysis' => [
			'previewMessage'    => ReadOnlyVerdict::Allow,
			// reanalyze, applyMessage, unapplyMessage, rejectMessage, saveDecisions → 403
		],

		// Chat celý vypnutý (D5) — i list/show, entry point server skrývá.
		'chat' => [],

		// MCP: filtr na read-tier nástroje dělá McpController (JSON-RPC
		// chyby, ne HTTP 403 — MCP klienti čtou JSON-RPC).
		'mcp' => [
			'rpc' => ReadOnlyVerdict::Allow,
		],

		// Majetek — náhled a nabídka odpisů za období jen čtou, provedení
		// zapisuje události (depreciationRun → 403). Zaúčtování stejně:
		// náhled čte, posting / postingCancel zapisují doklad → 403.
		'assets' => [
			'depreciationRunOptions' => ReadOnlyVerdict::Allow,
			'depreciationRunPreview' => ReadOnlyVerdict::Allow,
			'postingPreview'         => ReadOnlyVerdict::Allow,
		],

		// Doplňky (#178 D9): přehled a kontrola před vypnutím jen čtou.
		'addons' => [
			'list'         => ReadOnlyVerdict::Allow,
			'disableCheck' => ReadOnlyVerdict::Allow,
			// enable, disable, finish → 403 **záměrně**: mění `main.json`
			// a schéma zdroje dat — nepřidávat.
		],

		// Akce záznamu z modulů (`recordAction` / `run`, #172 D15) tu záměrně
		// **není**: akce je mutace a fail-closed ji ve stavu read_only
		// odmítne 403 — nepřidávat ani pro akce, které „jen čtou“. Totéž
		// popis dialogu živé akce (`describe`, #225 D1): dialog akce, která
		// neprojde, nemá co počítat.

		// senderRules, registry, bank, accounting, accbal → vše 403 (default)
	];

	public function verdict(Route $route): ReadOnlyVerdict
	{
		// Hosting endpointy řídí lifecycle *jiných* DS a mají vlastní
		// klíčovou auth. Read-only hosting DS, který by zablokoval
		// rekonciliaci celé flotily, je horší selhání než teoretická mutace
		// hosting dat — proto ALLOW.
		if (str_starts_with($route->controller, 'hosting')) {
			return ReadOnlyVerdict::Allow;
		}

		$actions = self::TABLE[$route->controller] ?? null;
		if ($actions === null) {
			return ReadOnlyVerdict::Deny403;
		}
		if (isset($actions[self::ANY])) {
			return $actions[self::ANY];
		}

		$action = $route->action;
		if ($route->controller === 'exchange') {
			$colon = strrpos($action, ':');
			if ($colon !== false) {
				$action = substr($action, $colon + 1);
			}
		}

		return $actions[$action] ?? ReadOnlyVerdict::Deny403;
	}
}
