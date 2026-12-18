<?php
declare(strict_types=1);

namespace Shipard\Module\Base\Persons;

use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Base\Persons\Send\SendPurposes;
use Shipard\Module\Base\Persons\Values\PersonContext;
use Shipard\Module\World\Validations\ValueRules;

class PersonsViewer extends TableViewer
{
	protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

	private const LABELS_CFG_ITEM = 'base.persons.viewerDetailLabels';

	/** Id filtru typu osoby (`person_type`, cfgItem base.persons.personTypes). */
	public const FILTER_PERSON_TYPE = 'person_type';

	private const PERSON_TYPES_CFG_ITEM = 'base.persons.personTypes';

	public function selectRows(?string $search, array $filters, int $pageNumber): array
	{
		$sql = 'SELECT `id`, `person_id`, `person_type`, `full_name`, `company_id`, `tax_id`,'
			. ' `email`, `phone`, `is_own`, `docState`, `docStateMain`'
			. ' FROM `' . $this->table . '`';

		$conditions = [];
		$params     = [];

		// viewGroup filter drives which doc-state tab is active.
		// Default: 'active' — show Koncept, V opravě and V pořádku.
		$viewGroup = 'active';
		$personType = null;
		foreach ($filters as $filter) {
			if ($filter['id'] === 'viewGroup') {
				$viewGroup = (string) $filter['value'];
			} elseif ($filter['id'] === self::FILTER_PERSON_TYPE) {
				$personType = $this->personTypeOf($filter['value'] ?? null);
			}
		}

		if ($viewGroup !== 'all') {
			[$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
			if ($vgSql !== '') {
				$conditions[] = $vgSql;
				$params       = array_merge($params, $vgParams);
			}
		}

		if ($personType !== null) {
			$conditions[] = '`person_type` = %i';
			$params[]     = $personType;
		}

		// Fulltext search across key columns
		if ($search !== null && $search !== '') {
			[$searchSql, $searchParams] = $this->buildSearchCondition(
				['full_name', 'company_id', 'email', 'person_id'],
				$search,
			);
			if ($searchSql !== '') {
				$conditions[] = $searchSql;
				$params       = array_merge($params, $searchParams);
			}
		}

		if ($conditions !== []) {
			$sql .= ' WHERE ' . implode(' AND ', $conditions);
		}

		// Razeni: v zalozce "Vse" cistou abecedou (stav ignorujeme), jinak
		// docStateMain ASC (Koncepty nahore, pak V oprave, pak V poradku)
		// a uvnitr skupiny abecedne.
		if ($viewGroup === 'all') {
			$sql .= ' ORDER BY `last_name` ASC, `first_name` ASC, `id` ASC';
		} else {
			$sql .= ' ORDER BY `docStateMain` ASC, `last_name` ASC, `first_name` ASC, `id` ASC';
		}

		[$offset, $limit] = $this->buildPaginationLimit($pageNumber);
		$sql .= ' LIMIT ' . $offset . ', ' . $limit;

		return $this->db->fetchAll($sql, ...$params);
	}

	/**
	 * Filtr typu osoby (#213 U13) — vlastní tlačítko lišty s volbami
	 * z cfgItem `base.persons.personTypes`; bez konfigurace filtr chybí.
	 * „Neurčeno“ je až na konci — ručně ho založit nejde, přijde jen
	 * importem (proklik #213).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function getFilters(): array
	{
		$options = [];
		$undefined = null;
		foreach ($this->personTypes() as $value => $label) {
			$option = ['value' => (string) $value, 'label' => $label];
			if ($value === PersonType::Undefined->value) {
				$undefined = $option;
				continue;
			}
			$options[] = $option;
		}
		if ($undefined !== null) {
			$options[] = $undefined;
		}
		if ($options === []) {
			return [];
		}

		return [[
			'id'        => self::FILTER_PERSON_TYPE,
			'label'     => $this->columnLabel('person_type', 'Person type'),
			'type'      => 'select',
			'keyword'   => 'type',
			'placement' => ViewerFilter::PLACEMENT_BAR,
			'options'   => $options,
		]];
	}

	/** @return array<int, string> typ osoby → název, v pořadí konfigurace */
	private function personTypes(): array
	{
		$types = $this->config?->cfgItem(self::PERSON_TYPES_CFG_ITEM);
		if (!is_array($types)) {
			return [];
		}
		$out = [];
		foreach ($types as $value => $entry) {
			if (is_array($entry) && preg_match('/^\d+$/', (string) $value) === 1) {
				$out[(int) $value] = (string) ($entry['name'] ?? $value);
			}
		}
		return $out;
	}

	/** Typ osoby z hodnoty filtru; hodnota mimo konfiguraci = bez filtru. */
	private function personTypeOf(mixed $value): ?int
	{
		if (!is_string($value) && !is_int($value)) {
			return null;
		}
		$text = trim((string) $value);
		if (preg_match('/^\d+$/', $text) !== 1 || !array_key_exists((int) $text, $this->personTypes())) {
			return null;
		}
		return (int) $text;
	}

	public function renderRow(array $rowData): array
	{
		$row = [
			'id' => (int) $rowData['id'],
			't1' => $rowData['full_name'] ?? '',
			'i1' => $rowData['person_id'] ?? null,
		];

		// Ikona řádku: fyzická osoba (1) / neurčeno (0) → user,
		// právnická osoba (2) → company (building).
		$personType = (int) ($rowData['person_type'] ?? 0);
		$row['icon'] = $personType === 2 ? 'company' : 'user';

		// Line 2: badge "Vlastní" for is_own, then IČO/DIČ, plus state badge for non-default states
		$t2 = [];
		if (!empty($rowData['is_own'])) {
			$t2[] = ['text' => $this->text('own', 'Own'), 'class' => 'primary'];
		}
		if (!empty($rowData['company_id'])) {
			$t2[] = ['text' => $this->text('rowCompanyId', 'Company ID: {value}', ['value' => $rowData['company_id']])];
		}
		if (!empty($rowData['tax_id'])) {
			$t2[] = ['text' => $this->text('rowTaxId', 'Tax ID: {value}', ['value' => $rowData['tax_id']])];
		}

		$docState  = (int) ($rowData['docState'] ?? 10);
		$cfg       = DocStateConfig::fromCfgItem($this->config?->cfgItem($this->docStatesCfgItem));
		$stateData = $cfg->getState($docState);
		$stateStyle = $stateData['stateStyle'] ?? 'concept';

		// Stav jen tam, kde nese informaci (#153 D98): Koncept nese prouzek,
		// V poradku je bezny stav — pravidlo je v TableViewer::rowStateTag().
		$stateTag = $this->rowStateTag($docState);
		if ($stateTag !== null) {
			$t2[] = $stateTag;
		}

		$row['t2'] = $t2 !== [] ? $t2 : null;

		// Line 3: e-mail or phone
		$row['t3'] = !empty($rowData['email'])
			? $rowData['email']
			: (!empty($rowData['phone']) ? $rowData['phone'] : null);

		// Row-level state style for CSS coloring in the viewer list
		$row['stateStyle'] = $stateStyle;

		return $row;
	}

	/**
	 * Hlavička detailu: full_name jako titulek, identifikátory v podtitulku
	 * (firma: IČO · DIČ · kód osoby; fyzická osoba: datum narození · kód
	 * osoby), ikona podle typu osoby (company / user — stejné mapování jako
	 * renderRow()). Štítek stavu přidává builder (#136 D20).
	 */
	protected function detailHeader(array $record): DetailHeader
	{
		$personType = (int) ($record['person_type'] ?? 0);

		$subtitleParts = [];
		if ($personType === 2) {
			if (!empty($record['company_id'])) {
				$subtitleParts[] = $this->text('headerCompanyId', 'Company ID {value}', ['value' => $record['company_id']]);
			}
			if (!empty($record['tax_id'])) {
				$subtitleParts[] = $this->text('headerTaxId', 'Tax ID {value}', ['value' => $record['tax_id']]);
			}
		} else {
			$birthDate = $this->formatDate($record['birth_date'] ?? null);
			if ($birthDate !== null) {
				$subtitleParts[] = $this->text('headerBirthDate', 'Date of birth {date}', ['date' => $birthDate]);
			}
		}
		if (!empty($record['person_id'])) {
			$subtitleParts[] = $this->text('headerPersonCode', 'Person code {value}', ['value' => $record['person_id']]);
		}

		$fullName = trim((string) ($record['full_name'] ?? ''));

		return new DetailHeader(
			$fullName !== '' ? $fullName : $this->sharedText('untitled', '(untitled)'),
			$subtitleParts !== [] ? implode(' · ', $subtitleParts) : null,
			$personType === 2 ? 'company' : 'user',
		);
	}

	/** Příznak Vlastní za štítkem stavu. */
	protected function detailBadges(array $record): array
	{
		return !empty($record['is_own']) ? [['label' => $this->text('own', 'Own'), 'style' => 'primary']] : [];
	}

	/**
	 * Jediný tab Přehled s composite obsahem: vlastnosti záznamu + kontakty
	 * + adresy. Identifikátory z hlavičky (IČO, DIČ, datum narození, kód
	 * osoby) se v Přehledu neopakují — zrcadlí PersonsForm::buildHeaderInfo.
	 * Přílohy osoby dodá builder na konec Přehledu (#136 D21).
	 */
	protected function detailTabs(array $record): array
	{
		return [[
			'id'      => 'overview',
			'label'   => $this->defaultOverviewLabel(),
			'content' => $this->buildOverviewContent($record),
		]];
	}

	public function getToolbarActions(?array $selectedRow): array
	{
		// Základ dává Přidat a Otevřít; Z registru je akce seznamu — v liště
		// je vždy, výběr řádku ji neschovává (#213 D197).
		$actions = parent::getToolbarActions($selectedRow);

		$personDefs = ($this->config?->cfgItem('base.persons.viewerDefaults') ?? [])['toolbarActions'] ?? [];
		$def = $personDefs['import_from_registry'] ?? ['name' => 'From registry', 'variant' => 'secondary'];

		$actions[] = [
			'id'      => 'import_from_registry',
			'label'   => $def['name']    ?? 'From registry',
			'variant' => $def['variant'] ?? 'secondary',
			'icon'    => 'cloud-download',
		];

		return $actions;
	}

	// -------------------------------------------------------------------------
	// Private — overview tab
	// -------------------------------------------------------------------------

	/**
	 * Composite obsah Přehledu: vlastnosti (Identifikace / Kontakt / Osobní
	 * údaje), kontakty a adresy jako properties řádky. Prázdné sekce se
	 * vynechávají.
	 */
	private function buildOverviewContent(array $record): array
	{
		$blocks = [];

		// IČO, DIČ, kód osoby a datum narození jsou v hlavičce detailu —
		// tady zůstávají méně časté identifikátory.
		$identityItems = [];
		$this->addItem($identityItems, $this->columnLabel('vat_id', 'VAT ID'), $record['vat_id'] ?? null);
		$this->addItem($identityItems, $this->columnLabel('court_registration', 'Court registration'), $record['court_registration'] ?? null);
		$this->addItem($identityItems, $this->columnLabel('gov_e_box_id', 'Government e-box ID'), $record['gov_e_box_id'] ?? null);

		// Telefon čitelně podle země osoby (#118 D21) — uložený tvar je kanonický.
		$country = $this->personContext()->country((int) ($record['id'] ?? 0));
		$contactItems = [];
		$this->addItem($contactItems, $this->columnLabel('email', 'E-mail'), $record['email'] ?? null);
		$this->addItem($contactItems, $this->columnLabel('phone', 'Phone'), $this->readablePhone($record['phone'] ?? null, $country));
		$this->addItem($contactItems, $this->columnLabel('web', 'Website'), $record['web'] ?? null);

		$personalItems = [];
		$this->addItem($personalItems, $this->columnLabel('national_id', 'National ID number'), $record['national_id'] ?? null);
		$this->addItem($personalItems, $this->columnLabel('id_card_number', 'ID card number'), $record['id_card_number'] ?? null);

		$groups = [];
		if ($identityItems !== []) {
			$groups[] = ['title' => $this->sharedText('groupIdentity', 'Identity'), 'items' => $identityItems];
		}
		if ($contactItems !== []) {
			$groups[] = ['title' => $this->text('contact', 'Contact'), 'items' => $contactItems];
		}
		if ($personalItems !== []) {
			$groups[] = ['title' => $this->text('groupPersonal', 'Personal data'), 'items' => $personalItems];
		}
		if ($groups !== []) {
			$blocks[] = ['type' => 'properties', 'groups' => $groups];
		}

		// Kontakty — properties řádky (label = jméno, value = funkce · e-mail · telefon)
		$contactRowItems = $this->buildContactItems((int) $record['id']);
		if ($contactRowItems !== []) {
			$blocks[] = [
				'type'   => 'properties',
				'groups' => [[
					'title' => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'contacts', 'Contacts'),
					'items' => $contactRowItems,
				]],
			];
		}

		// Adresy — properties řádky (label = název adresy / typ, value = display_line)
		$addressItems = $this->buildAddressItems((int) $record['id']);
		if ($addressItems !== []) {
			$blocks[] = [
				'type'   => 'properties',
				'groups' => [[
					'title' => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'addresses', 'Addresses'),
					'items' => $addressItems,
				]],
			];
		}

		if ($blocks === []) {
			return [
				'type' => 'empty',
				'text' => $this->text('noDetails', 'No further details.'),
			];
		}
		if (count($blocks) === 1) {
			return $blocks[0];
		}

		return ['type' => 'composite', 'blocks' => $blocks];
	}

	/**
	 * Kontakty osoby jako properties položky. Label je jméno kontaktu,
	 * value spojuje funkci, e-mail, telefon a účely odesílání přes „·“;
	 * bez detailů „—“.
	 *
	 * @return array<int, array{label: string, value: string}>
	 */
	private function buildContactItems(int $personId): array
	{
		$contacts = $this->db->fetchAll(
			'SELECT * FROM `base_persons_contacts` WHERE `person` = %i ORDER BY `order_pos`',
			$personId,
		);
		$country = $this->personContext()->country($personId);

		$items = [];
		foreach ($contacts as $c) {
			$label = trim((string) ($c['name'] ?? ''));
			if ($label === '') {
				$label = $this->text('contact', 'Contact');
			}

			$parts = [];
			foreach (['role', 'email', 'phone'] as $col) {
				$v = $col === 'phone' ? $this->readablePhone($c[$col] ?? null, $country) : trim((string) ($c[$col] ?? ''));
				if ($v !== null && $v !== '') {
					$parts[] = $v;
				}
			}

			// Účely odesílání (#90 D34) — na co se kontakt při odesílání použije.
			$purposes = SendPurposes::labels(SendPurposes::decode($c['send_purposes'] ?? null) ?? [], $this->config);
			if ($purposes !== []) {
				$parts[] = implode(', ', $purposes);
			}

			$items[] = ['label' => $label, 'value' => $parts !== [] ? implode(' · ', $parts) : '—'];
		}

		return $items;
	}

	/**
	 * Adresy osoby jako properties položky. Label je název adresy; pokud
	 * chybí, použije se lokalizovaný typ adresy z cfgItem addressTypes.
	 *
	 * @return array<int, array{label: string, value: string}>
	 */
	private function buildAddressItems(int $personId): array
	{
		$addresses = $this->db->fetchAll(
			'SELECT `name`, `address_type`, `display_line` FROM `base_persons_addresses` WHERE `person` = %i ORDER BY `order_pos`',
			$personId,
		);
		if ($addresses === []) {
			return [];
		}

		$typeLabels = [];
		$cfgTypes = $this->config?->cfgItem('base.persons.addressTypes');
		if (is_array($cfgTypes)) {
			foreach ($cfgTypes as $key => $entry) {
				$typeLabels[(int) $key] = (string) ($entry['name'] ?? $key);
			}
		}

		$items = [];
		foreach ($addresses as $a) {
			$value = trim((string) ($a['display_line'] ?? ''));
			if ($value === '') {
				continue;
			}
			$label = trim((string) ($a['name'] ?? ''));
			if ($label === '') {
				$label = $typeLabels[(int) ($a['address_type'] ?? 0)] ?? $this->text('address', 'Address');
			}
			$items[] = ['label' => $label, 'value' => $value];
		}

		return $items;
	}

	// -------------------------------------------------------------------------
	// Private — formátovací helpery
	// -------------------------------------------------------------------------

	/**
	 * Text vieweru z katalogu `base.persons.viewerDetailLabels` (sekce `texts`).
	 *
	 * @param array<string, scalar> $params
	 */
	private function text(string $key, string $englishFallback, array $params = []): string
	{
		return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
	}

	/** @param array<int, array{label: string, value: string}> $items */
	private function addItem(array &$items, string $label, mixed $value): void
	{
		if ($value !== null && $value !== '') {
			$items[] = ['label' => $label, 'value' => (string) $value];
		}
	}

	/** Telefon v čitelném tvaru (`+420 577 123 456`) podle země osoby; prázdný → null. */
	private function readablePhone(mixed $phone, string $country): ?string
	{
		$text = is_string($phone) ? trim($phone) : '';
		return $text === '' ? null : ValueRules::format(ValueRules::PHONE, $text, $country);
	}

	/** Země osoby podle D18 (sídlo → první adresa → zdroj dat) — šev pro testy. */
	protected function personContext(): PersonContext
	{
		return new PersonContext($this->db->getDibiConnection(), $this->dsConfig?->getCountry() ?? 'cz');
	}
}
