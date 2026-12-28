<?php
declare(strict_types=1);

namespace Shipard\Api;

class Router
{
	private const string PREFIX = '/api/v1';

	public function resolve(string $path, string $method): Route|Response
	{

		if (!str_starts_with($path, self::PREFIX)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		$subpath = substr($path, strlen(self::PREFIX));

		// Exact special endpoints
		if ($subpath === '/_openapi.json') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('openapi', 'spec');
		}

		if ($subpath === '/_meta/tables') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('meta', 'tables');
		}

		if (str_starts_with($subpath, '/_meta/tables/')) {
			$table = substr($subpath, strlen('/_meta/tables/'));
			if ($table === '' || str_contains($table, '/')) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('meta', 'table', $table);
		}

		if ($subpath === '/_ui/navigation') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('ui', 'navigation');
		}

		if ($subpath === '/_ui/dashboard') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('dashboard', 'index');
		}

		// GET /_ui/dashboard/summary — generované AI shrnutí feedu (SSE)
		if ($subpath === '/_ui/dashboard/summary') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('dashboard', 'summary');
		}

		// GET /_ui/section-badges — badge stavů sekcí navigace (UI shells Fáze 3)
		if ($subpath === '/_ui/section-badges') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('dashboard', 'sectionBadges');
		}

		// GET /_ui/ds-about — panel „O zdroji dat" (read-only agregace, Issue #41).
		// Záměrně mimo prefix /_ui/settings, aby se nezaplétal do settings page
		// mechanismu (/_ui/settings/page/{id}).
		if ($subpath === '/_ui/ds-about') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('dsAbout', 'about');
		}

		// GET /_ui/overview — Přehled firmy (read-only agregace, jen admin; #120).
		if ($subpath === '/_ui/overview') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('overview', 'index');
		}

		// GET /_ui/status-items — položky stavového řádku (jen přihlášený; #128 D6).
		if ($subpath === '/_ui/status-items') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('statusItems', 'index');
		}

		if ($subpath === '/_ui/settings/navigation') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('settings', 'navigation');
		}

		// Nastavení účtu — vlastní navigační strom. Sdílí controller `settings`
		// (page/savePage account stránek jde přes /_ui/settings/page/{id},
		// scope řeší definice), jen jiná action pro strom.
		if ($subpath === '/_ui/account/navigation') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('settings', 'accountNavigation');
		}

		if (str_starts_with($subpath, '/_ui/settings/page/')) {
			$pageId = substr($subpath, strlen('/_ui/settings/page/'));
			if ($pageId === '' || str_contains($pageId, '/')) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			// pageId jede ve slotu `table` (Route nemá dedikovaný string slot).
			return match ($method) {
				'GET'   => new Route('settings', 'page', $pageId),
				'POST'  => new Route('settings', 'savePage', $pageId),
				default => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		if ($subpath === '/_app/info') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('app', 'info');
		}

		// Web app manifest (PWA) — veřejný, fetchuje ho prohlížeč bez tokenu.
		if ($subpath === '/_app/manifest') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('app', 'manifest');
		}

		if ($subpath === '/_app/avatar') {
			// Avatar nenese slot v URL — uživatel se bere z tokenu (AuthContext).
			// Všechny metody vyžadují auth (na rozdíl od brandingGet, který je
			// exempt) — avatar je per-uživatel a není veřejný.
			return match ($method) {
				'GET'    => new Route('app', 'avatarGet'),
				'POST'   => new Route('app', 'avatarUpload'),
				'DELETE' => new Route('app', 'avatarDelete'),
				default  => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		if (str_starts_with($subpath, '/_app/branding/')) {
			$slot = substr($subpath, strlen('/_app/branding/'));
			if ($slot === '' || str_contains($slot, '/')) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			// Akce per metoda — GET je veřejný (výjimka v AuthMiddleware
			// je dvojice controller / akce), POST/DELETE vyžadují auth.
			return match ($method) {
				'GET'    => new Route('app', 'brandingGet', $slot),
				'POST'   => new Route('app', 'brandingUpload', $slot),
				'DELETE' => new Route('app', 'brandingDelete', $slot),
				default  => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		if (str_starts_with($subpath, '/_ui/viewer/')) {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return $this->resolveViewerRoute($subpath);
		}

		if (str_starts_with($subpath, '/_ui/form/')) {
			return $this->resolveFormRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_ui/lookup/')) {
			return $this->resolveLookupRoute($subpath, $method);
		}

		// /_ui/addons… — stránka Doplňky v Nastavení (#178 D1).
		if ($subpath === '/_ui/addons' || str_starts_with($subpath, '/_ui/addons/')) {
			return $this->resolveAddonsRoute($subpath, $method);
		}

		// GET /_ui/pages/{globalPageId}[/cards/{cardId}] — stránka modulu
		// skládaná serverem a líné tělo její karty (#194 D1, D3).
		if (str_starts_with($subpath, '/_ui/pages/')) {
			return $this->resolvePagesRoute($subpath, $method);
		}

		// /_ui/mini-apps… — seznam miniaplikací a jejich vlastní endpointy
		// (#184 U4, U5).
		if ($subpath === '/_ui/mini-apps' || str_starts_with($subpath, '/_ui/mini-apps/')) {
			return $this->resolveMiniAppsRoute($subpath, $method);
		}

		// POST /_ui/record-action/{table}/{recordId}/{globalActionId} — akce
		// záznamu s obsluhou v modulu (#172 D12).
		if (str_starts_with($subpath, '/_ui/record-action/')) {
			return $this->resolveRecordActionRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_attachments')) {
			return $this->resolveAttachmentRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_chat/conversations')) {
			return $this->resolveChatRoute($subpath, $method);
		}

		if ($subpath === '/_mail/incoming') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', 'receiveIncoming');
		}

		if ($subpath === '/_mail/import') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', 'importMessage');
		}

		// Import odeslané zprávy ze starého systému (#104 D1).
		if ($subpath === '/_mail/sent/import') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('sentMessages', 'import');
		}

		// Odeslat znovu odeslanou zprávu (#90 D44).
		if (str_starts_with($subpath, '/_sent-messages/')) {
			if (!preg_match('#^/_sent-messages/(\d+)/resend$#', $subpath, $m) || (int) $m[1] <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('sentMessages', 'resend', null, (int) $m[1]);
		}

		// Adresy, ze kterých zdroj dat smí odesílat (#90 D39).
		if ($subpath === '/_mail/sender-addresses') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', 'senderAddresses');
		}

		if (str_starts_with($subpath, '/_mail/messages/')) {
			return $this->resolveMailMessagesRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_mail/senders/')) {
			return $this->resolveMailSendersRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_mail/sender-rules/')) {
			return $this->resolveMailSenderRulesRoute($subpath, $method);
		}

		if ($subpath === '/_mail/auto-archive/undo') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('senderRules', 'undoAutoArchive');
		}

		// Portál hostingu (D10) — funguje jen s aktivním modulem hosting.core,
		// gating na chybějící tabulku dělá kontroler (router je module-unaware).
		if ($subpath === '/_hosting/portal/my-datasources') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingPortal', 'myDatasources');
		}

		// Self-service zakládání DS z portálu (hosting-08 D4).
		if ($subpath === '/_hosting/portal/create-meta') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingPortal', 'createMeta');
		}

		if ($subpath === '/_hosting/portal/check-web-id') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingPortal', 'checkWebId');
		}

		if ($subpath === '/_hosting/portal/create-datasource') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingPortal', 'createDatasource');
		}

		// Odpojení účtu od zdroje dat z portálu (#44 D14).
		if ($subpath === '/_hosting/portal/leave-datasource') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingPortal', 'leaveDatasource');
		}

		// OIDC Provider hostingu (D2) — gating (modul + issuer setting) dělá
		// kontroler; discovery cesta odpovídá RP skládání
		// rtrim(issuer,'/') + '/.well-known/openid-configuration'.
		if (str_starts_with($subpath, '/_hosting/oidc/')) {
			return $this->resolveHostingOidcRoute($subpath, $method);
		}

		// Zařízení ↔ server (#177, docs/native-bridge.md §7.2) — ověření
		// session administrátora nebo podpisem zařízení i gating na modul
		// core.devices dělá kontroler.
		if ($subpath === '/_devices' || str_starts_with($subpath, '/_devices/')) {
			return $this->resolveDevicesRoute($subpath, $method);
		}

		// Provisioning API pro DS servery (D3) — autentizaci klíčem
		// shpd_hk_ i gating dělá kontroler (endpointy jsou exempt).
		if (str_starts_with($subpath, '/_hosting/server/')) {
			return $this->resolveHostingServerRoute($subpath, $method);
		}

		// AI gateway (D5) — autentizaci gateway tokenem shpd_gw_ i gating
		// dělá kontroler (endpoint je exempt); jiné cesty pod ai-gw → 404.
		if (str_starts_with($subpath, '/_hosting/ai-gw/')) {
			return $this->resolveHostingAiGatewayRoute($subpath, $method);
		}

		// Lookup pro mail-routery (D4) — autentizaci klíčem shpd_hk_
		// routeru i gating dělá kontroler (endpoint je exempt).
		if ($subpath === '/_hosting/mail/lookup') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingMail', 'lookup');
		}
		// Report mail-routeru (#208 D9) — auth stejně jako lookup.
		if ($subpath === '/_hosting/mail/report') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('hostingMail', 'report');
		}

		if (str_starts_with($subpath, '/_registry/')) {
			return $this->resolveRegistryRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/docs/document/')) {
			return $this->resolveExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/persons/person/')) {
			return $this->resolvePersonsExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/items/item/')) {
			return $this->resolveItemsExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/bank/statement/')) {
			return $this->resolveBankExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/users/user/')) {
			return $this->resolveUsersExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/assets/')) {
			return $this->resolveAssetsExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/workOrders/workOrder/')) {
			return $this->resolveWorkOrdersExchangeRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_exchange/content-tags/')) {
			return $this->resolveContentTagsRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_alerts')) {
			return $this->resolveAlertsRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_tasks/')) {
			return $this->resolveTasksRoute($subpath, $method);
		}

		// GET /_reports — katalog reportů
		if ($subpath === '/_reports') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('reports', 'catalog');
		}

		// GET /_reports/{reportId} — spuštění reportu (parametry v query).
		// Id reportu je tečkované (economy.accounting.generalLedger) a jede
		// ve slotu `table` (Route nemá dedikovaný string slot).
		if (str_starts_with($subpath, '/_reports/')) {
			$reportId = substr($subpath, strlen('/_reports/'));
			if (!preg_match('#^[a-z][a-zA-Z0-9.]*$#', $reportId)) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('reports', 'run', $reportId);
		}

		// GET /_prints/{printId}/{recordId} — tisk nad jedním záznamem
		// (format a jazyk v query). Id tisku je tečkované a jede ve slotu
		// `table`, stejně jako id reportu.
		if (str_starts_with($subpath, '/_prints/')) {
			// GET /_prints/text-variables — proměnné pro formulář textu na
			// tiscích (#90 D51); není to tisk záznamu, jede před vzorem níže.
			if ($subpath === '/_prints/text-variables') {
				if ($method !== 'GET') {
					return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
				}
				return new Route('prints', 'textVariables');
			}
			if (!preg_match('#^/_prints/([a-z][a-zA-Z0-9.]*)/(\d+)(/send-draft|/send)?$#', $subpath, $m)) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			// Odeslání záznamu e-mailem (#90 D38): návrh je čtení, odeslání zápis.
			[$action, $allowed] = match ($m[3] ?? '') {
				'/send-draft' => ['sendDraft', 'GET'],
				'/send'       => ['send', 'POST'],
				default       => ['run', 'GET'],
			};
			if ($method !== $allowed) {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('prints', $action, $m[1], (int) $m[2]);
		}

		// Tiskové úlohy pro účtenkové tiskárny (#177 task 4b, docs/prints.md
		// kap. 14). `jobId` je UUID a jede ve slotu `key`.
		if ($subpath === '/_print-jobs' || str_starts_with($subpath, '/_print-jobs/')) {
			return $this->resolvePrintJobsRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_setup')) {
			return $this->resolveSetupRoute($subpath, $method);
		}

		if (str_starts_with($subpath, '/_accbal')) {
			return $this->resolveAccbalRoute($subpath, $method);
		}

		// POST /_accounting/reaccount — přeúčtování dokladu ve stavu 40
		if ($subpath === '/_accounting/reaccount') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('accounting', 'reaccount');
		}

		// POST /_vat/filing-compose — přepočet snapshotu podání DPH (stav 10)
		if ($subpath === '/_vat/filing-compose') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingCompose');
		}

		// POST /_vat/filing-files — soubory podání pro daňový portál (#55 X6)
		if ($subpath === '/_vat/filing-files') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingFiles');
		}

		// POST /_vat/filing-header-from-profile — hlavička konceptu znovu z profilu (#55 F3-5)
		if ($subpath === '/_vat/filing-header-from-profile') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingHeaderFromProfile');
		}

		// POST /_vat/report-period-lock — zamknout / odemknout instanci tvrzení (#55 D25)
		if ($subpath === '/_vat/report-period-lock') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'reportPeriodLock');
		}

		// POST /_vat/registration-tax-office — správce daně na registraci k DPH (#55 D30)
		if ($subpath === '/_vat/registration-tax-office') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'registrationTaxOffice');
		}

		// POST /_vat/filing-account — zaúčtování podaného přiznání DPH (#55 D28–D31)
		if ($subpath === '/_vat/filing-account') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingAccount');
		}

		// POST /_vat/filing-import — import starého podání DPH (#55 D38)
		if ($subpath === '/_vat/filing-import') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingImport');
		}

		// POST /_vat/filing-import-finish — přechod importovaného podání do Podáno (#55 D38)
		if ($subpath === '/_vat/filing-import-finish') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('vat', 'filingImportFinish');
		}

		// POST /_bank/import-statement — import bankovního výpisu (multipart)
		if ($subpath === '/_bank/import-statement') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('bank', 'importStatement');
		}

		// POST /_bank/reaccount — přeúčtování transakce ve stavu 40
		if ($subpath === '/_bank/reaccount') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('bank', 'reaccount');
		}

		// Majetek — „Odpisy za období“ (docs/assets.md D33):
		//   GET  /_assets/depreciation-run/options
		//   GET  /_assets/depreciation-run/preview?scope=&period=[&asset=]
		//   POST /_assets/depreciation-run
		if ($subpath === '/_assets/depreciation-run/options' || $subpath === '/_assets/depreciation-run/preview') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('assets', str_ends_with($subpath, '/options') ? 'depreciationRunOptions' : 'depreciationRunPreview');
		}
		if ($subpath === '/_assets/depreciation-run') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('assets', 'depreciationRun');
		}

		// Majetek — „Odpisy a zaúčtování za období“ (docs/assets.md D50–D55):
		//   GET  /_assets/posting/preview?period=
		//   POST /_assets/posting          {period}
		//   POST /_assets/posting/cancel   {period}
		if ($subpath === '/_assets/posting/preview') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('assets', 'postingPreview');
		}
		if ($subpath === '/_assets/posting' || $subpath === '/_assets/posting/cancel') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('assets', $subpath === '/_assets/posting' ? 'posting' : 'postingCancel');
		}

		// POST /_docs/corrective {docId} — Vystavit opravný doklad k potvrzené
		// faktuře (#92 D6, tasks/corrective-doc-exchange.md U8)
		if ($subpath === '/_docs/corrective') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('docs', 'corrective');
		}

		if ($subpath === '/_mcp') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mcp', 'rpc');
		}

		if ($subpath === '/persons/registry' || str_starts_with($subpath, '/persons/registry/')) {
			return $this->resolvePersonsRegistryRoute($subpath, $method);
		}

		if ($subpath === '/_auth/login') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'login');
		}

		if ($subpath === '/_auth/refresh') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'refresh');
		}

		if ($subpath === '/_auth/logout') {
			if ($method !== 'DELETE') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'logout');
		}

		if ($subpath === '/_auth/oidc/start') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'oidcStart');
		}

		if ($subpath === '/_auth/oidc/callback') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'oidcCallback');
		}

		if ($subpath === '/_auth/oidc/exchange') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'oidcExchange');
		}

		// Start připojení účtu pozvánkou (#44 D9) — {token, provider} → {url}.
		if ($subpath === '/_auth/oidc/link-start') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', 'oidcLinkStart');
		}

		// Potvrzení připojení účtu pozvánkou (#44 D17) — {code}. Pod cestou
		// callbacku, protože jen tam prohlížeč pošle cookie vazby (D15).
		$linkActions = [
			'/_auth/oidc/callback/pending' => 'oidcLinkPending',
			'/_auth/oidc/callback/confirm' => 'oidcLinkConfirm',
			'/_auth/oidc/callback/cancel'  => 'oidcLinkCancel',
		];
		if (isset($linkActions[$subpath])) {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('auth', $linkActions[$subpath]);
		}

		if ($subpath === '/_auth/password/forgot') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'forgot');
		}

		if ($subpath === '/_auth/password/reset') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'reset');
		}

		// Komu patří odkaz z e-mailu (#44 D18) — {token}, nespotřebuje ho.
		if ($subpath === '/_auth/token-info') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'tokenInfo');
		}

		if ($subpath === '/_auth/password/change') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'change');
		}

		if ($subpath === '/_auth/sessions') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'sessions');
		}

		if ($subpath === '/_auth/sessions/revoke-others') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'sessionsRevokeOthers');
		}

		if (preg_match('#^/_auth/sessions/(\d+)$#', $subpath, $m) === 1) {
			if ($method !== 'DELETE') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'sessionDelete', null, (int) $m[1]);
		}

		if (preg_match('#^/_users/(\d+)/invite$#', $subpath, $m) === 1) {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('password', 'invite', null, (int) $m[1]);
		}

		// Generic CRUD: /api/v1/{table} or /api/v1/{table}/{id}
		if (!str_starts_with($subpath, '/')) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		$rest = substr($subpath, 1);
		$parts = explode('/', $rest, 3);

		if (count($parts) === 1 && $parts[0] !== '') {
			$table = $parts[0];
			return match ($method) {
				'GET'  => new Route('crud', 'list', $table),
				'POST' => new Route('crud', 'create', $table),
				default => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		if (count($parts) === 3 && $parts[0] !== '' && $parts[1] !== '' && $parts[2] !== '') {
			$table  = $parts[0];
			$rawId  = $parts[1];
			$action = $parts[2];

			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}

			if ($action === 'doc-state-options') {
				if ($method !== 'GET') {
					return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
				}
				return new Route('crud', 'docStateOptions', $table, (int) $rawId);
			}

			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
			$table = $parts[0];
			$rawId = $parts[1];

			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}

			$id = (int) $rawId;
			return match ($method) {
				'GET'    => new Route('crud', 'show', $table, $id),
				'PUT'    => new Route('crud', 'update', $table, $id),
				'PATCH'  => new Route('crud', 'patch', $table, $id),
				'DELETE' => new Route('crud', 'delete', $table, $id),
				default  => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveMailSendersRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_mail/senders/'));
		if (preg_match('#^(\d+)/password$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', 'setSenderPassword', null, $id);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveMailMessagesRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_mail/messages/'));

		// Ruční nahrání souborů z dashboardu (tasks/mail-dashboard-upload.md).
		// Literál před parsováním {ndx} — 'upload' není číselné ndx.
		if ($rest === 'upload') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', 'uploadMessages');
		}

		// Archivovat vše v sekci Ostatní + Vrátit z toastu
		// (tasks/mail-other-attention.md D5). Literály před parsováním {ndx}.
		if ($rest === 'archive-informational' || $rest === 'restore-archived') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('mail', $rest === 'archive-informational' ? 'archiveInformational' : 'restoreArchived');
		}

		// Message-centrické akce nad dokumentovým návrhem poslední analýzy
		// (tasks/mail-message-centric.md A4). Preview je GET (read-only),
		// zbytek POST. `decisions` = průběžné ukládání rozhodnutí z review
		// modalu (tasks/mail-review-decisions-persist.md, #76).
		if (preg_match('#^(\d+)/(reanalyze|apply|unapply|reject|preview|decisions)$#', $rest, $m)) {
			$ndx = (int) $m[1];
			$action = $m[2];
			if ($ndx <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			$expectedMethod = $action === 'preview' ? 'GET' : 'POST';
			if ($method !== $expectedMethod) {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			// Akce nad analyzovanou zprávou (docs/mail/api-contract.md §9).
			// Nová akce = tři místa: tahle mapa, dispatchAnalysis() v
			// public/index.php (jinak 500 „Unknown analysis action") a
			// ReadOnlyPolicy (aspoň komentář + test).
			$controllerAction = match ($action) {
				'reanalyze' => 'reanalyze',
				'apply'     => 'applyMessage',
				'unapply'   => 'unapplyMessage',
				'reject'    => 'rejectMessage',
				'preview'   => 'previewMessage',
				'decisions' => 'saveDecisions',
			};
			return new Route('analysis', $controllerAction, null, $ndx);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveHostingOidcRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_hosting/oidc/'));

		$actions = [
			'.well-known/openid-configuration' => ['GET', 'discovery'],
			'jwks'                             => ['GET', 'jwks'],
			'authorize'                        => ['GET', 'authorize'],
			'approve'                          => ['POST', 'approve'],
			'token'                            => ['POST', 'token'],
		];
		if (!isset($actions[$rest])) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		[$expectedMethod, $action] = $actions[$rest];
		if ($method !== $expectedMethod) {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('hostingOidc', $action);
	}

	private function resolvePrintJobsRoute(string $subpath, string $method): Route|Response
	{
		// Nová akce = řádek v ReadOnlyPolicy (výchozí je 403).
		if ($subpath === '/_print-jobs') {
			[$action, $allowed, $jobId] = ['create', 'POST', null];
		} elseif (preg_match('#^/_print-jobs/([0-9a-fA-F-]{36})(/result)?$#D', $subpath, $m)) {
			[$action, $allowed, $jobId] = ($m[2] ?? '') === '/result'
				? ['result', 'POST', $m[1]]
				: ['get', 'GET', $m[1]];
		} else {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		if ($method !== $allowed) {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('printJobs', $action, key: $jobId);
	}

	private function resolveDevicesRoute(string $subpath, string $method): Route|Response
	{
		// Nová akce = řádek v ReadOnlyPolicy (výchozí je 403). Bez přihlášení
		// je zavřená, dokud ji AuthMiddleware nevyjmenuje (EXEMPT / OPTIONAL).
		$actions = [
			'/_devices/challenge'        => ['POST', 'challenge'],
			'/_devices/register'         => ['POST', 'register'],
			'/_devices/self'             => ['GET', 'self'],
			'/_devices/self/peripherals' => ['PUT', 'peripherals'],
			'/_devices/printer-profiles' => ['GET', 'printerProfiles'],
		];
		if (!isset($actions[$subpath])) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		[$expectedMethod, $action] = $actions[$subpath];
		if ($method !== $expectedMethod) {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('devices', $action);
	}

	private function resolveHostingServerRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_hosting/server/'));

		$actions = [
			'reconcile' => ['POST', 'reconcile'],
			'queue'     => ['GET', 'queue'],
			'confirm'   => ['POST', 'confirm'],
			'stats'     => ['POST', 'stats'],
			'ds-users'  => ['POST', 'dsUsers'],
		];
		if (!isset($actions[$rest])) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		[$expectedMethod, $action] = $actions[$rest];
		if ($method !== $expectedMethod) {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('hostingServer', $action);
	}

	private function resolveHostingAiGatewayRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_hosting/ai-gw/'));

		// Jediná cesta — klienti Anthropicu appendují /v1/messages
		// k base_url; cokoli jiného pod ai-gw je 404.
		if ($rest !== 'v1/messages') {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('hostingAiGateway', 'messages');
	}

	private function resolveRegistryRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_registry/'));
		if ($rest === 'import') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('registry', 'import');
		}

		if (preg_match('#^from-message/(\d+)$#', $rest, $m)) {
			$ndx = (int) $m[1];
			if ($ndx <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('registry', 'fromMessage', null, $ndx);
		}

		if (preg_match('#^documents/(\d+)/extract-text$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('registry', 'extractText', null, $id);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveMailSenderRulesRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_mail/sender-rules/'));
		if (preg_match('#^(\d+)/(confirm|reject)$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$controllerAction = match ($m[2]) {
				'confirm' => 'confirmRule',
				'reject'  => 'rejectRule',
			};
			return new Route('senderRules', $controllerAction, null, $id);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/docs/document/'));
		if (!in_array($rest, ['validate', 'preview', 'apply', 'interpret'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', $rest);
	}

	/**
	 * Person flow routes share the `exchange` dispatcher with documents so
	 * authentication and controller wiring stay in one place. Action is
	 * prefixed with `person:` to disambiguate.
	 */
	private function resolvePersonsExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/persons/person/'));
		if (!in_array($rest, ['validate', 'preview', 'apply'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', "person:{$rest}");
	}

	/**
	 * Item flow routes share the `exchange` dispatcher with documents and
	 * persons. Action prefixed with `item:` to disambiguate.
	 */
	private function resolveItemsExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/items/item/'));
		if (!in_array($rest, ['validate', 'preview', 'apply'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', "item:{$rest}");
	}

	/**
	 * Import uživatelů (#93 D7) sdílí `exchange` dispatcher; akce s prefixem
	 * `user:`. Bez `preview` — není co rozhodovat, párování je jednoznačné.
	 */
	private function resolveUsersExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/users/user/'));
		if (!in_array($rest, ['validate', 'apply'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', "user:{$rest}");
	}

	/**
	 * Import majetku (#83 fáze 6) sdílí `exchange` dispatcher: karta
	 * s historií `asset:validate` / `asset:apply` (bez `preview` — není co
	 * rozhodovat) a doplnění karty na doklady `docLinks:apply`. Vždy POST.
	 */
	private function resolveAssetsExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/assets/'));
		$action = match ($rest) {
			'asset/validate'  => 'asset:validate',
			'asset/apply'     => 'asset:apply',
			'doc-links/apply' => 'docLinks:apply',
			default           => null,
		};
		if ($action === null) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', $action);
	}

	/**
	 * Import zakázek (#110 D25, D26) sdílí `exchange` dispatcher:
	 * `workOrder:validate` / `workOrder:apply` (bez `preview`). Vždy POST.
	 */
	private function resolveWorkOrdersExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/workOrders/workOrder/'));
		if (!in_array($rest, ['validate', 'apply'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', "workOrder:{$rest}");
	}

	/**
	 * Bank statement flow sdílí `exchange` dispatcher; akce s prefixem
	 * `bank:` (vzor person/item).
	 */
	private function resolveBankExchangeRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/bank/statement/'));
		if (!in_array($rest, ['validate', 'preview', 'apply'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}
		return new Route('exchange', "bank:{$rest}");
	}

	/**
	 * Obsahové štítky (tasks/content-tag-ui.md D26/D27) — vlastní dispatcher
	 * `contentTags`: ExchangeController bere jen appliery a dispatchExchange
	 * nedostává auth/tables, které tyhle endpointy potřebují.
	 */
	private function resolveContentTagsRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_exchange/content-tags/'));
		return match (true) {
			$rest === 'materialize' && $method === 'POST' => new Route('contentTags', 'materialize'),
			$rest === 'overview' && $method === 'GET'     => new Route('contentTags', 'overview'),
			$rest === 'tag-items' && $method === 'POST'   => new Route('contentTags', 'tagItems'),
			in_array($rest, ['materialize', 'overview', 'tag-items'], true)
				=> Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			default => Response::error('NOT_FOUND', 'Not found', 404),
		};
	}

	private function resolveAlertsRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_alerts'));

		// GET /_alerts/registry
		if ($rest === '/registry') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('alerts', 'registry');
		}

		// POST /_alerts/run-due
		if ($rest === '/run-due') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('alerts', 'runDue');
		}

		// POST /_alerts/checks/{checkId}/run
		if (preg_match('#^/checks/([a-z][a-z0-9_.]*)/run$#', $rest, $m)) {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			// Použijeme `table` slot pro checkId (Route nemá dedikovaný string slot).
			return new Route('alerts', 'runCheck', $m[1]);
		}

		// POST /_alerts/alerts/{id}/{snooze|dismiss|unsnooze}
		if (preg_match('#^/alerts/(\d+)/(snooze|dismiss|unsnooze)$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('alerts', $m[2], null, $id);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	/** Komentáře úkolů (#199 U6) — obsluha v TasksController. */
	private function resolveTasksRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_tasks'));

		// POST /_tasks/tasks/{id}/comments
		if (preg_match('#^/tasks/(\d{1,9})/comments$#', $rest, $m)) {
			if ((int) $m[1] <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('tasks', 'addComment', null, (int) $m[1]);
		}

		// PATCH /_tasks/comments/{commentId}
		if (preg_match('#^/comments/(\d{1,9})$#', $rest, $m)) {
			if ((int) $m[1] <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'PATCH') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('tasks', 'editComment', null, (int) $m[1]);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	/** Routy panelu dsSetup (docs/ds-setup.md D14). */
	private function resolveSetupRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_setup'));

		// GET /_setup/checklist
		if ($rest === '/checklist') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'checklist');
		}

		// POST /_setup/parameters
		if ($rest === '/parameters') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'parameters');
		}

		// GET /_setup/vat-registration-prefill
		if ($rest === '/vat-registration-prefill') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'vatRegistrationPrefill');
		}

		// GET /_setup/bank-account-candidates
		if ($rest === '/bank-account-candidates') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'bankAccountCandidates');
		}

		// POST /_setup/bank-accounts
		if ($rest === '/bank-accounts') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'bridgeBankAccounts');
		}

		// GET /_setup/accounting-items-offer
		if ($rest === '/accounting-items-offer') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'accountingItemsOffer');
		}

		// POST /_setup/accounting-items
		if ($rest === '/accounting-items') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('setup', 'generateAccountingItems');
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	/**
	 * POST /_accbal/match — dávkové přeúčtování clearingových úhrad na účet
	 * otevřeného předpisu (#69 D4; kontrakt s importem, docs/accbal.md §5.7).
	 */
	private function resolveAccbalRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_accbal'));

		if ($rest === '/match') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('accbal', 'match');
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolvePersonsRegistryRoute(string $subpath, string $method): Route|Response
	{
		// GET /persons/registry — search
		if ($subpath === '/persons/registry') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('personsRegistry', 'search');
		}

		$rest = substr($subpath, strlen('/persons/registry/'));

		// POST /persons/registry/import
		if ($rest === 'import') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('personsRegistry', 'import');
		}

		// GET /persons/registry/{country}/{companyId}
		if (preg_match('#^([a-zA-Z]{2})/([^/]+)$#', $rest, $m)) {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$country   = strtolower($m[1]);
			$companyId = $m[2];
			// Pack (country, companyId) into the `table` slot — Route has no
			// dedicated multi-string slot. Dispatcher splits on the colon.
			return new Route('personsRegistry', 'fetchPerson', $country . ':' . $companyId);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveChatRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_chat/conversations'));

		// /_chat/conversations
		if ($rest === '' || $rest === '/') {
			return match ($method) {
				'GET'  => new Route('chat', 'list'),
				'POST' => new Route('chat', 'create'),
				default => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		// /_chat/conversations/{id}
		if (preg_match('#^/(\d+)$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return match ($method) {
				'GET'    => new Route('chat', 'show', null, $id),
				'PATCH'  => new Route('chat', 'rename', null, $id),
				'DELETE' => new Route('chat', 'delete', null, $id),
				default  => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
			};
		}

		// POST /_chat/conversations/{id}/messages — streamed chat turn (SSE)
		if (preg_match('#^/(\d+)/messages$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('chat', 'sendMessage', null, $id);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveAttachmentRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_attachments'));

		// GET /_attachments (list)
		if ($rest === '' || $rest === '/') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('attachment', 'list');
		}

		// POST /_attachments/upload
		if ($rest === '/upload') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('attachment', 'upload');
		}

		// Routes with {id}: /_attachments/{id}/...
		if (preg_match('#^/(\d+)(/(.+))?$#', $rest, $m)) {
			$id = (int) $m[1];
			if ($id <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			$action = $m[3] ?? '';

			// GET /_attachments/{id}/download
			if ($action === 'download') {
				if ($method !== 'GET') {
					return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
				}
				return new Route('attachment', 'download', null, $id);
			}

			// GET /_attachments/{id}/thumbnail
			if ($action === 'thumbnail') {
				if ($method !== 'GET') {
					return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
				}
				return new Route('attachment', 'thumbnail', null, $id);
			}

			// POST /_attachments/{id}/restore
			if ($action === 'restore') {
				if ($method !== 'POST') {
					return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
				}
				return new Route('attachment', 'restore', null, $id);
			}

			// PATCH /_attachments/{id}
			if ($action === '' && $method === 'PATCH') {
				return new Route('attachment', 'patch', null, $id);
			}

			// DELETE /_attachments/{id}
			if ($action === '' && $method === 'DELETE') {
				return new Route('attachment', 'delete', null, $id);
			}
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveFormRoute(string $subpath, string $method): Route|Response
	{

		$rest = substr($subpath, strlen('/_ui/form/'));
		$parts = explode('/', $rest);
		$count = count($parts);

		if ($count < 2 || $parts[0] === '') {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		$table = $parts[0];
		$action = $parts[1];

		// GET /_ui/form/{table}/meta
		if ($count === 2 && $action === 'meta') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('form', 'meta', $table);
		}

		// GET /_ui/form/{table}/meta/{id}
		if ($count === 3 && $action === 'meta') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$rawId = $parts[2];
			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return new Route('form', 'meta', $table, (int) $rawId);
		}

		// GET /_ui/form/{table}/attachment-preview/{id}
		// Skupiny příloh záznamu pro panel náhledu ve formuláři (#202 U8).
		if ($count === 3 && $action === 'attachment-preview') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$rawId = $parts[2];
			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return new Route('form', 'attachmentPreview', $table, (int) $rawId);
		}

		// POST /_ui/form/{table}/save
		if ($count === 2 && $action === 'save') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('form', 'save', $table);
		}

		// PUT /_ui/form/{table}/save/{id}
		if ($count === 3 && $action === 'save') {
			if ($method !== 'PUT') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$rawId = $parts[2];
			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return new Route('form', 'save', $table, (int) $rawId);
		}

		// POST /_ui/form/{table}/recalculate
		if ($count === 2 && $action === 'recalculate') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('form', 'recalculate', $table);
		}

		// GET /_ui/form/{table}/subtable/{tabId}/{parentId}
		// Sloupce + vyrenderované řádky sub-tabulky rodičovského formu
		// (docs/edit-forms.md kap. 15). tabId = id tabu typu `subtable`.
		if ($count === 4 && $action === 'subtable') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$tabId = $parts[2];
			$rawId = $parts[3];
			if (preg_match('/^[A-Za-z0-9_]+$/', $tabId) !== 1) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return new Route('form', 'subtable', $table, (int) $rawId, key: $tabId);
		}

		// POST /_ui/form/{table}/subtable/{tabId}/{parentId}/move
		//   přesun řádku sub-tabulky o jednu pozici (issue #53, fáze 3);
		// POST /_ui/form/{table}/subtable/{tabId}/{parentId}/delete
		//   smazání řádku přes TableGateway dětské tabulky (#113 bod 2).
		$subtableActions = ['move' => 'subtableMove', 'delete' => 'subtableDelete'];
		if ($count === 5 && $action === 'subtable' && isset($subtableActions[$parts[4]])) {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			$tabId = $parts[2];
			$rawId = $parts[3];
			if (preg_match('/^[A-Za-z0-9_]+$/', $tabId) !== 1) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			if (!ctype_digit($rawId) || (int) $rawId <= 0) {
				return Response::error('NOT_FOUND', 'Not found', 404);
			}
			return new Route('form', $subtableActions[$parts[4]], $table, (int) $rawId, key: $tabId);
		}

		return Response::error('NOT_FOUND', 'Not found', 404);
	}

	private function resolveLookupRoute(string $subpath, string $method): Route|Response
	{
		$rest = substr($subpath, strlen('/_ui/lookup/'));
		$parts = explode('/', $rest);
		if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		[$table, $action] = $parts;

		// POST /_ui/lookup/{table}/create-defaults — výchozí hodnoty nového
		// záznamu z rodičovského formuláře (jen čte, nic nezapisuje).
		if ($action === 'create-defaults') {
			if ($method !== 'POST') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('lookup', 'createDefaults', $table);
		}

		if ($action !== 'search' && $action !== 'resolve') {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'GET') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}

		return new Route('lookup', $action, $table);
	}

	/**
	 * Stránky modulů (#194 D1, D3):
	 *
	 *   GET /_ui/pages/{globalPageId}                 → show
	 *   GET /_ui/pages/{globalPageId}/cards/{cardId}  → card
	 *
	 * Globální id stránky je `<id modulu>.<id>` (`economy.accounting.closing`)
	 * a jde do `Route::$key`, id karty do `Route::$subKey`. Jen GET: stránka
	 * čte, akce z ní jdou přes endpoint akcí záznamu.
	 */
	private function resolvePagesRoute(string $subpath, string $method): Route|Response
	{
		$parts = explode('/', substr($subpath, strlen('/_ui/pages/')));
		$count = count($parts);
		if (($count !== 1 && $count !== 3)
			|| preg_match('/^[a-z][a-z0-9]*\.[a-z][a-zA-Z0-9]*\.[a-z][a-zA-Z0-9]*$/', $parts[0]) !== 1
		) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($count === 3
			&& ($parts[1] !== 'cards' || preg_match(\Shipard\Core\Page\PageContract::CARD_ID_PATTERN, $parts[2]) !== 1)
		) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'GET') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}

		return $count === 1
			? new Route('pages', 'show', key: $parts[0])
			: new Route('pages', 'card', key: $parts[0], subKey: $parts[2]);
	}

	/**
	 * Miniaplikace (#184 U4, U5):
	 *
	 *   GET  /_ui/mini-apps                    → index
	 *   GET  /_ui/mini-apps/{id}/op/{operace}  → read
	 *   POST /_ui/mini-apps/{id}/op/{operace}  → write
	 *
	 * Id miniaplikace jde do `Route::$key`, operace do `Route::$subKey`.
	 * Čtení a zápis jsou dvě akce: `ReadOnlyPolicy` je klíčovaná akcí, ne
	 * metodou, a zápis ve zdroji dat jen ke čtení projít nesmí. Která metoda
	 * operaci patří, ví až třída miniaplikace — nesoulad je 405 z controlleru.
	 */
	private function resolveMiniAppsRoute(string $subpath, string $method): Route|Response
	{
		if ($subpath === '/_ui/mini-apps') {
			if ($method !== 'GET') {
				return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
			}
			return new Route('miniApps', 'index');
		}

		$parts = explode('/', substr($subpath, strlen('/_ui/mini-apps/')));
		if (count($parts) !== 3
			|| $parts[1] !== 'op'
			|| preg_match(\Shipard\Core\MiniApp\MiniAppDeclaration::ID_PATTERN, $parts[0]) !== 1
			|| preg_match(\Shipard\Core\MiniApp\MiniAppRunner::OPERATION_PATTERN, $parts[2]) !== 1
		) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		return match ($method) {
			'GET'   => new Route('miniApps', 'read', key: $parts[0], subKey: $parts[2]),
			'POST'  => new Route('miniApps', 'write', key: $parts[0], subKey: $parts[2]),
			default => Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405),
		};
	}

	/**
	 * `/_ui/record-action/{table}/{recordId}/{globalActionId}` — globální id
	 * akce je `<id modulu>.<id akce>` (`economy.salesRegistration.uploadCertificate`)
	 * a jde do `Route::$key`. Jen POST: akce je mutace. S příponou
	 * `/describe` je to popis dialogu živé akce pro rozepsané hodnoty
	 * (akce `describe`) — také POST, hodnoty jdou v těle.
	 */
	private function resolveRecordActionRoute(string $subpath, string $method): Route|Response
	{
		$parts = explode('/', substr($subpath, strlen('/_ui/record-action/')));
		// `…/describe` za id akce = popis dialogu živé akce (#225 D1).
		$action = 'run';
		if (count($parts) === 4 && $parts[3] === 'describe') {
			$action = 'describe';
			array_pop($parts);
		}
		if (count($parts) !== 3) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		[$table, $rawId, $actionId] = $parts;

		if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1
			|| !ctype_digit($rawId) || (int) $rawId <= 0
			|| preg_match('/^[a-z][a-z0-9]*\.[a-z][a-zA-Z0-9]*\.[a-z][a-zA-Z0-9]*$/', $actionId) !== 1
		) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		if ($method !== 'POST') {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}

		return new Route('recordAction', $action, $table, (int) $rawId, key: $actionId);
	}

	/**
	 * Doplňky zdroje dat (#178 D1, D4):
	 *
	 *   GET  /_ui/addons                     → list
	 *   GET  /_ui/addons/{id}/disable-check  → disableCheck
	 *   POST /_ui/addons/{id}/enable|disable|finish
	 *
	 * `id` je ID modulu (`<skupina>.<modul>`) a jde do `Route::$key`. Nová
	 * akce = řádek v `ReadOnlyPolicy` jen pro čtení — změnové akce tam
	 * záměrně nejsou (výchozí je 403, D9).
	 */
	private function resolveAddonsRoute(string $subpath, string $method): Route|Response
	{
		if ($subpath === '/_ui/addons') {
			return $method === 'GET'
				? new Route('addons', 'list')
				: Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}

		$parts = explode('/', substr($subpath, strlen('/_ui/addons/')));
		if (count($parts) !== 2 || preg_match('/^[a-z][a-z0-9]*\.[a-z][a-zA-Z0-9]*$/', $parts[0]) !== 1) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		[$id, $segment] = $parts;

		$actions = [
			'disable-check' => ['GET', 'disableCheck'],
			'enable'        => ['POST', 'enable'],
			'disable'       => ['POST', 'disable'],
			'finish'        => ['POST', 'finish'],
		];
		if (!isset($actions[$segment])) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}
		[$expected, $action] = $actions[$segment];
		if ($method !== $expected) {
			return Response::error('METHOD_NOT_ALLOWED', 'Method not allowed', 405);
		}

		return new Route('addons', $action, key: $id);
	}

	private function resolveViewerRoute(string $subpath): Route|Response
	{
		// Strip prefix: "/_ui/viewer/" → remaining path
		$rest = substr($subpath, strlen('/_ui/viewer/'));

		// Find the last "/" to split viewerId from action segment
		$lastSlash = strrpos($rest, '/');
		if ($lastSlash === false || $lastSlash === 0) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		$tail = substr($rest, $lastSlash + 1);

		// /_ui/viewer/{viewerId}/detail/{id}
		// Check if this is a detail route: the segment before the last "/" ends with /detail
		$beforeTail = substr($rest, 0, $lastSlash);
		$detailSlash = strrpos($beforeTail, '/');

		if ($detailSlash !== false) {
			$segment = substr($beforeTail, $detailSlash + 1);
			if ($segment === 'detail') {
				$viewerId = substr($beforeTail, 0, $detailSlash);
				if ($viewerId === '' || !ctype_digit($tail) || (int) $tail <= 0) {
					return Response::error('NOT_FOUND', 'Not found', 404);
				}
				return new Route('viewer', 'detail', $viewerId, (int) $tail);
			}

			// /_ui/viewer/{viewerId}/rows/{id} — jeden řádek gridu (#225 D9)
			if ($segment === 'rows' && ctype_digit($tail)) {
				$viewerId = substr($beforeTail, 0, $detailSlash);
				if ($viewerId === '' || (int) $tail <= 0) {
					return Response::error('NOT_FOUND', 'Not found', 404);
				}
				return new Route('viewer', 'row', $viewerId, (int) $tail);
			}
		}

		// /_ui/viewer/{viewerId}/meta or /_ui/viewer/{viewerId}/rows
		$viewerId = substr($rest, 0, $lastSlash);
		$action = $tail;

		if ($viewerId === '' || !in_array($action, ['meta', 'rows'], true)) {
			return Response::error('NOT_FOUND', 'Not found', 404);
		}

		return new Route('viewer', $action, $viewerId);
	}
}
