<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Mail;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Core\Mail\Preprocess\PreprocessErrorPresenter;
use Shipard\Module\Core\Mail\Preprocess\PreprocessRunner;

/**
 * Viewer došlých zpráv (core_mail_incoming_messages).
 *
 * Layout řádku podle spec §5.1:
 *   t1 — titulek: subject, u generického / prázdného předmětu a ručních
 *        zpráv ai_title (IncomingMessageTitle, D3)
 *   i1 — received_at relativní („před 2 h", „včera 14:32", „12. 3.")
 *   t2 — partner dokumentu (Osoba ?? partner_name), fallback odesílatel
 *        (tasks/mail-message-title-partner.md D7)
 *   i2 — badge primárního typu (barva dle cfgItem)
 *   t3 — [mailbox.name] + „od: odesílatel" (jen když t2 nese partnera)
 *        + první řádek body_plain (preview)
 *
 * Detail panel (§5.3): hlavička (předmět · partner · od: odesílatel ·
 * schránka · doručeno + štítky stavu, primárního typu, analýzy
 * a předzpracování) nad taby, taby Obsah (tělo, přílohy, technické údaje)
 * / Analýzy / Návrh / Originál. Přílohy kreslí tab Obsah
 * (`detailAttachments: "content"`, #136 D21).
 */
class IncomingMessagesViewer extends TableViewer
{
    private const LABELS_CFG_ITEM = 'core.mail.viewerDetailLabels';

    protected ?string $docStatesCfgItem = 'core.mail.docStatesIncoming';

    /** Vzory generických předmětů z cfgItem — memoizované per instance. */
    private ?array $genericPatterns = null;

    /** Barevné hinty pro badge primárního typu — klíč = cfgItem key. */
    private const PRIMARY_TYPE_SPAN_CLASS = [
        'invoiceReceived' => 'primary',
        'other'           => 'muted',
        'creditNote'      => 'warning',
        'order'           => 'success',
        'quotation'       => 'primary',
        'statement'       => 'muted',
        'complaint'       => 'danger',
    ];

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        // LEFT JOIN Osoby — smazaná/archivovaná Osoba nesmí řádek vyfiltrovat
        // (t2 pak padá na partner_name, P9).
        $sql = 'SELECT m.`id`, m.`message_id`, m.`subject`, m.`ai_title`, m.`source_type`,'
            . ' m.`sender_email`, m.`sender_name`,'
            . ' m.`primary_type`, m.`received_at`, m.`body_plain`, m.`docState`, m.`docStateMain`,'
            . ' m.`analysis_state`, m.`is_bulk`, m.`partner_person`, m.`partner_name`,'
            . ' p.`full_name` AS partner_full_name,'
            . ' m.`mailbox`, mb.`name` AS mailbox_name, mb.`mailbox_id` AS mailbox_code'
            . ' FROM `' . $this->table . '` m'
            . ' LEFT JOIN `core_mail_mailboxes` mb ON mb.`id` = m.`mailbox`'
            . ' LEFT JOIN `base_persons_persons` p ON p.`id` = m.`partner_person`';

        $conditions = [];
        $params     = [];

        // viewGroup filter (Active / Archive / Trash)
        $viewGroup = 'active';
        foreach ($filters as $filter) {
            if ($filter['id'] === 'viewGroup') {
                $viewGroup = (string) $filter['value'];
            }
        }

        if ($viewGroup !== 'all' && $this->docStatesCfgItem !== null && $this->config !== null) {
            $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
            $states = $cfg->getViewGroupStates($viewGroup);
            if ($states !== []) {
                $placeholders = implode(', ', array_fill(0, count($states), '%i'));
                $conditions[] = 'm.`docState` IN (' . $placeholders . ')';
                $params = array_merge($params, $states);
            } elseif ($viewGroup !== 'active') {
                // Prázdná skupina → vrátíme 0 řádků (nikoli všechno)
                $conditions[] = '1=0';
            }
        }

        // Fulltext search — subject i ai_title (vždy oba, D3), sender_email,
        // sender_name, partner (snapshot z canonicalu i jméno Osoby), body_plain
        // a kód zprávy message_id (plný i krátký tvar `YYMMDD-NNNN` z náhledu
        // dokladu je jeho podřetězec — tasks/mail-source-message-link.md D4)
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains([
                'm.`subject`', 'm.`ai_title`', 'm.`sender_email`', 'm.`sender_name`', 'm.`partner_name`',
                'p.`full_name`', 'm.`body_plain`', 'm.`message_id`',
            ], $search);
            $conditions[] = $searchSql;
            $params = array_merge($params, $searchParams);
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        // Řazení: docStateMain (Nová nahoře), pak chronologicky newest-first
        $sql .= ' ORDER BY m.`docStateMain` ASC, m.`received_at` DESC, m.`id` DESC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $docState  = (int) ($rowData['docState'] ?? 10);
        $stateStyle = $this->resolveStateStyle($docState);

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => $this->displayTitle($rowData),
            'i1'         => $this->formatRelativeDate($rowData['received_at'] ?? null),
            'stateStyle' => $stateStyle,
        ];

        // t2: partner dokumentu (Osoba, jinak jméno z canonicalu), fallback
        // odesílatel (sender_name, jinak sender_email) — D7.
        $senderName = trim((string) ($rowData['sender_name'] ?? ''));
        $senderEmail = trim((string) ($rowData['sender_email'] ?? ''));
        $sender = $senderName !== '' ? $senderName : $senderEmail;
        $partner = $this->partnerLabel($rowData);
        $row['t2'] = $partner !== '' ? $partner : ($sender !== '' ? $sender : null);

        // i2: primární typ (badge s lokalizovaným jménem a barvou dle typu)
        // + badge stavu AI analýzy (hodnota 0 = Bez analýzy se nezobrazuje)
        $primaryType = (string) ($rowData['primary_type'] ?? 'other');
        $typeLabel = $this->resolvePrimaryTypeLabel($primaryType);
        $i2 = [[
            'text'  => $typeLabel,
            'class' => self::PRIMARY_TYPE_SPAN_CLASS[$primaryType] ?? 'muted',
        ]];
        $analysisBadge = $this->buildAnalysisBadge((int) ($rowData['analysis_state'] ?? 0));
        if ($analysisBadge !== null) {
            $i2[] = [
                'text'  => $analysisBadge['label'],
                'class' => $this->rowStateClass($analysisBadge['style']),
            ];
        }
        if (!empty($rowData['is_bulk'])) {
            $i2[] = ['text' => $this->text('bulk', 'bulk'), 'class' => 'muted'];
        }
        $row['i2'] = $i2;

        // t3: [mailbox.name] + „od: odesílatel" (jen když ho t2 vytlačil
        // partner) + první řádek body_plain
        $mailboxName = trim((string) ($rowData['mailbox_name'] ?? ''));
        $bodyPreview = $this->firstBodyLine($rowData['body_plain'] ?? null, 100);
        $t3Parts = [];
        if ($mailboxName !== '') {
            $t3Parts[] = ['text' => '[' . $mailboxName . ']', 'class' => 'muted'];
        }
        if ($partner !== '' && $sender !== '') {
            $t3Parts[] = ['text' => $this->fromSender($sender), 'class' => 'muted'];
        }
        if ($bodyPreview !== '') {
            $t3Parts[] = ['text' => $bodyPreview];
        }
        $row['t3'] = $t3Parts !== [] ? $t3Parts : null;

        return $row;
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(
            'SELECT m.*, mb.`name` AS mailbox_name, mb.`mailbox_id` AS mailbox_code,'
            . ' p.`full_name` AS partner_full_name'
            . ' FROM `' . $this->table . '` m'
            . ' LEFT JOIN `core_mail_mailboxes` mb ON mb.`id` = m.`mailbox`'
            . ' LEFT JOIN `base_persons_persons` p ON p.`id` = m.`partner_person`'
            . ' WHERE m.`id` = %i',
            $recordId,
        );
    }

    protected function detailTabs(array $record): array
    {
        return [
            [
                'id'      => 'content',
                'label'   => $this->detailTabLabel('core.mail.viewerDetailLabels', 'content', 'Content'),
                'content' => $this->buildContentTab($record),
            ],
            [
                'id'      => 'analyses',
                'label'   => $this->detailTabLabel('core.mail.viewerDetailLabels', 'analyses', 'Analyses'),
                'content' => $this->buildAnalysesTab((int) $record['id']),
            ],
            // Návrh — dokumentový návrh poslední analýzy
            [
                'id'      => 'proposal',
                'label'   => $this->detailTabLabel('core.mail.viewerDetailLabels', 'proposal', 'Proposal'),
                'content' => $this->buildProposalTab($record),
            ],
            // Originál — raw .eml
            [
                'id'      => 'raw',
                'label'   => $this->detailTabLabel('core.mail.viewerDetailLabels', 'original', 'Original'),
                'content' => $this->buildRawSourceTab($record),
            ],
        ];
    }

    public function getToolbarActions(?array $selectedRow): array
    {
        // Základ dává Přidat a Otevřít; Přidat tu nese popisek pošty
        // („Nová zpráva“). Akce jedné zprávy (Zařadit do Spisovny, Znovu
        // analyzovat) jsou akce detailu — detailActions() (#213 D197).
        $actions = parent::getToolbarActions($selectedRow);

        $mailDefs = $this->mailToolbarDefs();

        if (isset($mailDefs['create']) && isset($actions[0]) && $actions[0]['id'] === 'create') {
            $actions[0]['label']   = $mailDefs['create']['name']    ?? $actions[0]['label'];
            $actions[0]['variant'] = $mailDefs['create']['variant'] ?? $actions[0]['variant'];
        }

        return $actions;
    }

    /**
     * Akce zprávy v detailu (#213 D197 — dřív v horní liště po výběru
     * řádku): Zařadit do Spisovny a Znovu analyzovat. Obsluhu má
     * `Viewer.svelte` (`handleDetailAction`).
     */
    protected function detailActions(array $record): array
    {
        $mailDefs = $this->mailToolbarDefs();
        $docState = (int) ($record['docState'] ?? 0);
        $actions = [];

        // "Zařadit do Spisovny" — ruční dispozice zprávy do base.registry,
        // viditelná mimo Koš (docState != 90): POST /_registry/from-message/{ndx}
        // → FormDialog nad novým Konceptem.
        if ($docState !== 90) {
            $fileDef = $mailDefs['fileToRegistry'] ?? ['name' => 'File to registry', 'variant' => 'secondary'];
            $actions[] = [
                'id'      => 'fileToRegistry',
                'label'   => $fileDef['name'] ?? 'File to registry',
                'kind'    => 'button',
                'variant' => $fileDef['variant'] ?? 'secondary',
                'meta'    => [
                    'messageNdx' => (int) $record['id'],
                ],
            ];
        }

        // "Znovu analyzovat" je viditelné jen když analysis_state ∈ {30, 70}
        // (Analyzováno / Analýza selhala) a zpráva není v Archivu/Koši —
        // zrcadlí validaci AnalysisController::reanalyze.
        $analysisState = (int) ($record['analysis_state'] ?? 0);
        if (($analysisState !== 30 && $analysisState !== 70) || $docState === 80 || $docState === 90) {
            return $actions;
        }

        // Inject seznam aktivních profilů → frontend dropdown bez další API
        // round-trip. Spec §5.3 chce dropdown s profily, ne číselné ID.
        $profiles = $this->db->fetchAll(
            'SELECT `id`, `profile_id`, `name` FROM `core_mail_ai_profiles`'
            . ' WHERE `is_active` = %i ORDER BY `is_default` DESC, `name` ASC',
            1,
        );
        $profileOptions = [];
        foreach ($profiles as $p) {
            $profileOptions[] = [
                'ndx' => (int) $p['id'],
                'profile_id' => (string) $p['profile_id'],
                'name' => (string) $p['name'],
            ];
        }

        $reanalyzeDef = $mailDefs['reanalyze'] ?? ['name' => 'Reanalyze', 'variant' => 'secondary'];
        $actions[] = [
            'id'      => 'reanalyze',
            'label'   => $reanalyzeDef['name']    ?? 'Reanalyze',
            'kind'    => 'button',
            'variant' => $reanalyzeDef['variant'] ?? 'secondary',
            'meta' => [
                'messageNdx' => (int) $record['id'],
                'profiles' => $profileOptions,
            ],
        ];

        return $actions;
    }

    /** @return array<string, array<string, mixed>> popisky a varianty akcí pošty */
    private function mailToolbarDefs(): array
    {
        return ($this->config?->cfgItem('core.mail.viewerDefaults') ?? [])['toolbarActions'] ?? [];
    }

    // -------------------------------------------------------------------------
    // Private — detail tabs
    // -------------------------------------------------------------------------

    /**
     * Hlavička detailu — předmět jako titulek, partner · od: odesílatel ·
     * schránka · doručeno v podtitulku (D7; bez partnera zůstává odesílatel
     * bez prefixu). Štítek stavu zprávy přidává builder (#136 D20).
     */
    protected function detailHeader(array $record): DetailHeader
    {
        $subject = $this->displayTitle($record);

        $senderName  = trim((string) ($record['sender_name'] ?? ''));
        $senderEmail = trim((string) ($record['sender_email'] ?? ''));
        $sender = match (true) {
            $senderName !== '' && $senderEmail !== '' => $senderName . ' <' . $senderEmail . '>',
            $senderName !== ''                        => $senderName,
            default                                   => $senderEmail,
        };

        $partner = $this->partnerLabel($record);
        $subtitleParts = [];
        if ($partner !== '') {
            $subtitleParts[] = $partner;
        }
        if ($sender !== '') {
            $subtitleParts[] = $partner !== '' ? $this->fromSender($sender) : $sender;
        }
        $mailbox = $this->formatMailbox($record);
        if ($mailbox !== '') {
            $subtitleParts[] = $mailbox;
        }
        $received = $this->formatDateTime($record['received_at'] ?? null);
        if ($received !== null) {
            $subtitleParts[] = $received;
        }

        return new DetailHeader(
            $subject !== '' ? $subject : $this->text('noSubject', '(no subject)'),
            $subtitleParts !== [] ? implode(' · ', $subtitleParts) : null,
        );
    }

    /**
     * Štítky za stavem zprávy: primární typ, stav AI analýzy a stav
     * technického předzpracování (0 = netýká se, skryto). Detail badge nemá
     * varianty `muted` ani `archive` — mapují se na `neutral`.
     */
    protected function detailBadges(array $record): array
    {
        $badges = [];

        $primaryType = (string) ($record['primary_type'] ?? 'other');
        $typeStyle = self::PRIMARY_TYPE_SPAN_CLASS[$primaryType] ?? 'muted';
        $badges[] = [
            'label' => $this->resolvePrimaryTypeLabel($primaryType),
            'style' => $typeStyle === 'muted' ? 'neutral' : $typeStyle,
        ];

        $analysisBadge = $this->buildAnalysisBadge((int) ($record['analysis_state'] ?? 0));
        if ($analysisBadge !== null) {
            $badges[] = [
                'label' => $analysisBadge['label'],
                'style' => $analysisBadge['style'] === 'archive' ? 'neutral' : $analysisBadge['style'],
            ];
        }

        $preprocessBadge = $this->buildCfgStateBadge('core.mail.preprocessStates', (int) ($record['preprocess_state'] ?? 0));
        if ($preprocessBadge !== null) {
            $badges[] = [
                'label' => $preprocessBadge['label'],
                'style' => $preprocessBadge['style'] === 'archive' ? 'neutral' : $preprocessBadge['style'],
            ];
        }

        return $badges;
    }

    /**
     * Badge stavu AI analýzy z cfgItem `core.mail.analysisStates`.
     * Hodnota 0 (Bez analýzy) se nezobrazuje → null.
     *
     * @return array{label: string, style: string}|null
     */
    private function buildAnalysisBadge(int $analysisState): ?array
    {
        return $this->buildCfgStateBadge('core.mail.analysisStates', $analysisState);
    }

    /**
     * Badge stavu z enumInt cfgItem (analysisStates, preprocessStates).
     * Hodnota 0 („netýká se") se nezobrazuje → null.
     *
     * @return array{label: string, style: string}|null
     */
    private function buildCfgStateBadge(string $cfgItemId, int $state): ?array
    {
        if ($state === 0 || $this->config === null) {
            return null;
        }

        $cfg = $this->config->cfgItem($cfgItemId);
        if (!is_array($cfg) || !isset($cfg[(string) $state])) {
            return null;
        }
        $entry = $cfg[(string) $state];

        return [
            'label' => (string) ($entry['name'] ?? $state),
            'style' => (string) ($entry['stateStyle'] ?? 'concept'),
        ];
    }

    private function buildContentTab(array $record): array
    {
        // Předmět, odesílatel, schránka, doručeno, typ a stav jsou v hlavičce
        // detailu nad taby (buildDetailHeader). Tady zůstávají jen technické
        // identifikátory zprávy.
        $techItems = [];
        // Když hlavička ukazuje titulek z AI místo generického předmětu,
        // původní předmět zůstává dohledatelný tady (D3).
        if ($this->usesAiTitle($record)) {
            $this->addItem($techItems, $this->columnLabel('subject', 'Subject'), $record['subject'] ?? null);
        }
        $this->addItem($techItems, $this->columnLabel('message_id', 'Message code'), $record['message_id'] ?? null);
        if (!empty($record['external_message_id'])) {
            $this->addItem($techItems, $this->columnLabel('external_message_id', 'External Message-ID'), (string) $record['external_message_id']);
        }

        $bodyHtml = (string) ($record['body_html'] ?? '');
        $bodyPlain = (string) ($record['body_plain'] ?? '');

        // Tělo: preferujeme HTML, fallback na plain. HTML je nedůvěryhodný
        // vstup (e-mail) — frontend ho renderuje v sandboxovaném iframe
        // (SandboxedHtml.svelte), do DB se ukládá raw (api-contract §7).
        $bodyContent = null;
        if ($bodyHtml !== '') {
            $bodyContent = ['type' => 'untrusted-html', 'html' => $bodyHtml];
        } elseif ($bodyPlain !== '') {
            $bodyContent = ['type' => 'text', 'text' => $bodyPlain];
        }

        $attachments = $this->fetchContentAttachments($record);

        // Skládáme bloky: tělo, přílohy a technické údaje jen pokud existují.
        // Tělo bez headingu — s hlavičkou nad taby začíná obsah rovnou textem.
        $blocks = [];
        if ($bodyContent !== null) {
            $blocks[] = $bodyContent;
        }
        if ($attachments !== []) {
            // Nadpis nese blok sám (`title`, #202 U3) — v širokém detailu
            // s náhledem přílohy vedle údajů blok zmizí celý i s nadpisem.
            $blocks[] = [
                'type'        => 'attachment-grid',
                'title'       => $this->detailTabLabel('core.mail.viewerDetailLabels', 'attachments', 'Attachments'),
                'attachments' => $attachments,
            ];
        }
        // Selhané předzpracování nejdřív lidsky (karta, tasks/mail-preprocess-
        // error-messages.md D3a), technický blok „Předzpracování" zůstává pod ní.
        $preprocessFailure = $this->buildPreprocessFailure($record);
        if ($preprocessFailure !== null) {
            $blocks[] = ['type' => 'failure', 'failure' => $preprocessFailure];
        }
        $preprocessItems = $this->buildPreprocessItems($record);
        if ($preprocessItems !== []) {
            $blocks[] = [
                'type'   => 'properties',
                'groups' => [['title' => $this->text('groupPreprocess', 'Preprocessing'), 'items' => $preprocessItems]],
            ];
        }
        if ($techItems !== []) {
            $blocks[] = [
                'type'   => 'properties',
                'groups' => [['title' => $this->text('groupTechnical', 'Technical details'), 'items' => $techItems]],
            ];
        }

        if ($blocks === []) {
            return [
                'type' => 'empty',
                'text' => $this->detailText('core.mail.viewerDetailLabels', 'noContent', 'The message has no content.'),
            ];
        }
        if (count($blocks) === 1) {
            return $blocks[0];
        }

        return ['type' => 'composite', 'blocks' => $blocks];
    }

    /**
     * Výsledky technického předzpracování z `preprocess_state` +
     * `preprocess_log` (stav, pokusy, výsledek per akce, čas). Prázdné pro
     * zprávy, kterých se předzpracování netýká (stav 0 bez logu).
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function buildPreprocessItems(array $record): array
    {
        $state = (int) ($record['preprocess_state'] ?? 0);
        $log = PreprocessRunner::decodeLog($record['preprocess_log'] ?? null);
        if ($state === 0 && $log === []) {
            return [];
        }

        $items = [];
        $badge = $this->buildCfgStateBadge('core.mail.preprocessStates', $state);
        $this->addItem($items, $this->columnLabel('preprocess_state', 'Preprocess state'), $badge['label'] ?? (string) $state);

        if (($log['trigger'] ?? null) === PreprocessRunner::TRIGGER_ISDOC) {
            // ISDOC-only běh (#81): žádná pravidla, runner spuštěn jen kvůli
            // importu — bez tohoto řádku by blok ukazoval jen stav a ISDOC.
            $this->addItem($items, $this->text('triggeredBy', 'Triggered by'), $this->text('triggerIsdocImport', 'ISDOC import'));
        }

        $plan = is_array($log['plan'] ?? null) ? $log['plan'] : [];
        $ruleIds = [];
        foreach ($plan as $entry) {
            if (is_array($entry) && ($entry['ruleId'] ?? '') !== '') {
                $ruleIds[] = (string) $entry['ruleId'];
            }
        }
        $this->addItem($items, $this->text('rules', 'Rules'), implode(', ', $ruleIds));

        $attempts = (int) ($log['attempts'] ?? 0);
        if ($attempts > 0) {
            $this->addItem($items, $this->text('attempts', 'Attempts'), (string) $attempts);
        }

        foreach (is_array($log['results'] ?? null) ? $log['results'] : [] as $result) {
            if (!is_array($result)) {
                continue;
            }
            $label = trim(((string) ($result['ruleId'] ?? '')) . ' / ' . ((string) ($result['action'] ?? '')), ' /');
            $value = !empty($result['ok']) ? $this->text('resultOk', 'OK') : $this->text('error', 'Error');
            $note = trim((string) ($result['note'] ?? ''));
            if ($note !== '') {
                $value .= ' — ' . $note;
            }
            if (!empty($result['attachmentId'])) {
                $value .= ' ' . $this->text('attachmentRef', '(attachment #{id})', ['id' => (int) $result['attachmentId']]);
            }
            $this->addItem($items, $label !== '' ? $label : $this->text('action', 'Action'), $value);
        }

        if (!empty($log['isdoc']) && $log['isdoc'] !== 'skipped') {
            $this->addItem($items, $this->text('isdoc', 'ISDOC'), (string) $log['isdoc']);
        }
        $this->addItem($items, $this->text('finished', 'Finished'), $this->formatDateTime($log['finishedAt'] ?? null));

        return $items;
    }

    /**
     * Lidská hláška selhaného předzpracování pro blok `failure` tabu Obsah
     * (tasks/mail-preprocess-error-messages.md D3a): stav 40 → varianta
     * `warning` podle kódů neúspěšných akcí, selhaný import ISDOC mimo
     * stav 40 → `info`. Null, když nic neselhalo. Tvar = PreprocessFailureInfo
     * + `finishedAt` (technické podrobnosti, sbalené).
     *
     * @return array<string, mixed>|null
     */
    private function buildPreprocessFailure(array $record): ?array
    {
        $info = new PreprocessErrorPresenter($this->config)
            ->fromLog((int) ($record['preprocess_state'] ?? 0), $record['preprocess_log'] ?? null);
        if ($info === null) {
            return null;
        }
        $log = PreprocessRunner::decodeLog($record['preprocess_log'] ?? null);
        return $info->toArray() + ['finishedAt' => $this->formatDateTime($log['finishedAt'] ?? null)];
    }

    /**
     * Upozornění pro tab Návrh (D3b) — jen ve stavu 40 „Hotovo s chybami";
     * selhaný ISDOC (stav 40 nenastavuje) sem nepatří, ten je jen v Obsahu.
     *
     * @return array{kind: string, title: string, text: string}|null
     */
    private function buildPreprocessWarning(array $record): ?array
    {
        if ((int) ($record['preprocess_state'] ?? 0) !== PreprocessRunner::STATE_DONE_WITH_ERRORS) {
            return null;
        }
        $presenter = new PreprocessErrorPresenter($this->config);
        $info = $presenter->fromLog(PreprocessRunner::STATE_DONE_WITH_ERRORS, $record['preprocess_log'] ?? null);
        return $info === null ? null : $presenter->proposalWarning($info);
    }

    /**
     * Obsahové přílohy zprávy pro blok `attachment-grid` (AttachmentGrid).
     * Vylučuje raw .eml (raw_source_attachment); velikost posíláme v bajtech,
     * formátuje frontend (formatFileSize v api/attachments.js).
     *
     * `generated` = příloha vygenerovaná předzpracováním (provenance
     * `metadata.generatedBy`), frontend ji označí badgem.
     *
     * @return array<int, array{id: int, name: string, mime_type: string, file_size: int, generated: bool}>
     */
    private function fetchContentAttachments(array $record): array
    {
        $rawId = isset($record['raw_source_attachment']) && $record['raw_source_attachment'] !== null
            ? (int) $record['raw_source_attachment']
            : null;

        // Seznam obsahových příloh = core_attachments_files.table_id = 303 AND record_id = msg.id
        // s vyloučením raw .eml (raw_source_attachment_ndx)
        $sql = 'SELECT `id`, `name`, `file_name`, `file_size`, `mime_type`, `metadata`'
            . ' FROM `core_attachments_files`'
            . ' WHERE `table_id` = %i AND `record_id` = %i AND `is_deleted` = 0';
        $params = [303, (int) $record['id']];

        if ($rawId !== null) {
            $sql .= ' AND `id` != %i';
            $params[] = $rawId;
        }

        $sql .= ' ORDER BY `att_order` ASC, `name` ASC';

        $files = $this->db->fetchAll($sql, ...$params);
        $out = [];
        foreach ($files as $f) {
            $out[] = [
                'id'        => (int) $f['id'],
                'name'      => (string) ($f['name'] ?? $f['file_name']),
                'mime_type' => (string) ($f['mime_type'] ?? ''),
                'file_size' => (int) ($f['file_size'] ?? 0),
                'generated' => PreprocessRunner::isGeneratedAttachment((array) $f),
            ];
        }

        return $out;
    }

    private function buildAnalysesTab(int $messageId): array
    {
        // Nevalidní výstup úspěšného běhu poznáme podle forenzního wrapperu
        // (`AnalysisController` ho skládá s `_validationError` jako prvním
        // klíčem) — bez tahání celého canonical_json per běh.
        $invalidMarker = '{"_validationError"';
        $analyses = $this->db->fetchAll(
            'SELECT `id`, `analyzed_at`, `status`, `model_name`, `model_version`, `prompt_version`,'
            . ' `confidence`, `cost_usd`, `duration_ms`, `canonical_json` IS NOT NULL AS `has_proposal`,'
            . ' LEFT(`canonical_json`, ' . strlen($invalidMarker) . ') = %s AS `invalid_output`,'
            . ' `resolution`, `error_message`'
            . ' FROM `core_mail_message_analyses`'
            . ' WHERE `message` = %i'
            . ' ORDER BY `analyzed_at` DESC',
            $invalidMarker,
            $messageId,
        );

        if ($analyses === []) {
            return [
                'type' => 'empty',
                'text' => $this->detailText('core.mail.viewerDetailLabels', 'noAnalyses', 'No AI analysis for this message yet.'),
            ];
        }

        $statusLabels = [
            1 => $this->text('analysisRunning', 'Running'),
            2 => $this->text('analysisSucceeded', 'Success'),
            3 => $this->text('analysisFailed', 'Failed'),
        ];
        $resolutionMap = $this->loadAnalysisResolutions();
        $presenter = new AnalysisErrorPresenter($this->db, $this->config);
        $rows = [];
        foreach ($analyses as $a) {
            $confidence = $a['confidence'] !== null ? number_format((float) $a['confidence'], 3) : '—';
            $cost = $a['cost_usd'] !== null ? '$' . number_format((float) $a['cost_usd'], 4) : '—';
            $duration = $a['duration_ms'] !== null
                ? number_format((int) $a['duration_ms'] / 1000, 1) . ' s'
                : '—';
            $resolution = $a['resolution'] !== null ? (int) $a['resolution'] : null;

            // Sloupec Chyba: lidský titulek (+ detail) z katalogu u selhaných
            // běhů a u běhů s nevalidním výstupem; technická hláška sem nejde.
            $error = '—';
            if ((int) ($a['status'] ?? 1) === 3) {
                $error = $this->failureCell($presenter->fromErrorMessage(
                    isset($a['error_message']) ? (string) $a['error_message'] : null,
                    isset($a['prompt_version']) ? (string) $a['prompt_version'] : null,
                ));
            } elseif (!empty($a['invalid_output'])) {
                $error = $this->failureCell($presenter->forInvalidOutput(
                    isset($a['prompt_version']) ? (string) $a['prompt_version'] : null,
                ));
            }

            $rows[] = [
                'analyzed_at' => $this->formatDateTime($a['analyzed_at'] ?? null),
                'status'      => $statusLabels[(int) ($a['status'] ?? 1)] ?? '—',
                'error'       => $error,
                'model'       => trim(($a['model_name'] ?? '') . ' ' . ($a['model_version'] ?? '')),
                'prompt'      => $a['prompt_version'] ?? '',
                'confidence'  => $confidence,
                'proposal'    => $this->yesNoText(!empty($a['has_proposal'])),
                'resolution'  => $resolution !== null
                    ? ($resolutionMap[$resolution]['name'] ?? (string) $resolution)
                    : '—',
                'cost'        => $cost,
                'duration'    => $duration,
            ];
        }

        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'analyzed_at', 'label' => $this->text('analysisTime', 'Time')],
                ['id' => 'status',      'label' => $this->text('status', 'Status')],
                // Hlavičky sloupců jsou krátké texty z katalogu — plný popisek
                // sloupce (`Čas analýzy`, `Verze promptu`) by desetisloupcovou
                // tabulku roztáhl. Chyba = hláška z katalogu chyb, Model = název
                // + verze, Návrh = příznak, Trvání v sekundách.
                ['id' => 'error',       'label' => $this->text('error', 'Error')],
                ['id' => 'model',       'label' => $this->text('model', 'Model')],
                ['id' => 'prompt',      'label' => $this->text('prompt', 'Prompt')],
                ['id' => 'confidence',  'label' => $this->columnLabel('confidence', 'Confidence', 'core_mail_message_analyses')],
                ['id' => 'proposal',    'label' => $this->detailTabLabel(self::LABELS_CFG_ITEM, 'proposal', 'Proposal')],
                ['id' => 'resolution',  'label' => $this->columnLabel('resolution', 'Resolution', 'core_mail_message_analyses')],
                ['id' => 'cost',        'label' => $this->text('analysisCost', 'Cost')],
                ['id' => 'duration',    'label' => $this->text('duration', 'Duration')],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Tab „Návrh" — dokumentový návrh poslední úspěšné analýzy (D1: nejvýše
     * jeden). Vrací custom content type `proposal` s jednou kartou: typ,
     * confidence pásmo (runtime resolver), summary z canonicalu, verdikt
     * (resolution badge), hint dalších nálezů (`secondary_findings`)
     * a akce Použít / Zamítnout / Detail. Bez návrhu prázdný stav
     * s klasifikací zprávy.
     *
     * Selhání (tasks/mail-analysis-error-messages.md D3a, D5): při
     * `analysis_state = 70` nese obsah `failure` z poslední selhané
     * analýzy — frontend kreslí kartu selhání místo prázdného stavu
     * (klasifikace se pak neposílá; `primary_type` je ve stavu 70 jen
     * výchozí hodnota) nebo nad starším návrhem, pokud existuje. Návrh
     * s nevalidním výstupem (`_validationError`) nese vlastní
     * `proposal.failure` kategorie `invalidOutput`.
     *
     * Předzpracování ve stavu 40 (tasks/mail-preprocess-error-messages.md
     * D3b): `preprocessWarning` {kind, title, text} ve všech větvích —
     * návrh i klasifikace vznikly bez dokumentu, který mělo předzpracování
     * vytvořit; frontend ho kreslí nad kartou selhání i nad návrhem.
     */
    private function buildProposalTab(array $record): array
    {
        $messageId = (int) $record['id'];
        $presenter = new AnalysisErrorPresenter($this->db, $this->config);
        $failure = (int) ($record['analysis_state'] ?? 0) === IncomingMessageDocument::ANALYSIS_FAILED
            ? $this->buildFailure($messageId, $presenter)
            : null;
        $preprocessWarning = $this->buildPreprocessWarning($record);

        $analysis = $this->db->fetchRow(
            'SELECT * FROM `core_mail_message_analyses`'
            . ' WHERE `message` = %i AND `status` = %i'
            . ' ORDER BY `analyzed_at` DESC, `id` DESC LIMIT 1',
            $messageId, 2,
        );

        if ($analysis === null || $analysis['canonical_json'] === null || $analysis['canonical_json'] === '') {
            $content = [
                'type' => 'proposal',
                'proposal' => null,
                'failure' => $failure,
                'preprocessWarning' => $preprocessWarning,
            ];
            if ($failure === null) {
                $content['classification'] = [
                    'primary_type' => (string) ($record['primary_type'] ?? 'other'),
                    'primary_type_label' => $this->primaryTypeLabelFor((string) ($record['primary_type'] ?? 'other')),
                ];
            }
            return $content;
        }

        $canonical = json_decode((string) $analysis['canonical_json'], true);
        $canonical = is_array($canonical) ? $canonical : [];
        $aiFailed = isset($canonical['_validationError']);
        $proposalFailure = $aiFailed
            ? $this->failurePayload(
                $presenter->forInvalidOutput(isset($analysis['prompt_version']) ? (string) $analysis['prompt_version'] : null),
                $analysis,
            )
            : null;

        $proposedType = (string) ($analysis['proposed_type'] ?? 'other');
        $confidence = $analysis['confidence'] !== null ? (float) $analysis['confidence'] : null;
        $resolution = $analysis['resolution'] !== null ? (int) $analysis['resolution'] : null;
        $resolutionMap = $this->loadAnalysisResolutions();

        $band = null;
        if (!$aiFailed && $resolution === null) {
            $resolver = new AnalysisConfidenceResolver($this->db);
            $profileNdx = $analysis['profile'] !== null ? (int) $analysis['profile'] : null;
            $contentTags = AnalysisConfidenceResolver::contentTagsFrom($this->config);
            $band = $resolver->bandForAnalysis(
                $confidence,
                $profileNdx,
                $canonical,
                $contentTags,
                // Štítky položek pokrytých řádků — jeden dotaz na zprávu (#89 D19).
                AnalysisConfidenceResolver::itemTagsFor($this->db, $contentTags, [$canonical]),
            );
        }

        $docState = (int) ($record['docState'] ?? 0);
        $actionable = !$aiFailed
            && $resolution === null
            && (int) ($record['analysis_state'] ?? 0) === 30
            && $docState !== 80 && $docState !== 90;

        return [
            'type' => 'proposal',
            'failure' => $failure,
            'preprocessWarning' => $preprocessWarning,
            'proposal' => [
                'analysisNdx'        => (int) $analysis['id'],
                'messageNdx'         => $messageId,
                'ai_failed'          => $aiFailed,
                'failure'            => $proposalFailure,
                'proposed_type'      => $proposedType,
                'proposed_type_label' => $this->primaryTypeLabelFor($proposedType),
                'confidence'         => $confidence !== null ? round($confidence, 3) : null,
                'band'               => $band,
                'summary'            => $aiFailed ? null : $this->summarizeExtractedJson((string) $analysis['canonical_json']),
                'resolution'         => $resolution,
                'resolution_label'   => $resolution !== null
                    ? ($resolutionMap[$resolution]['name'] ?? (string) $resolution)
                    : null,
                'resolution_style'   => $resolution !== null
                    ? ($resolutionMap[$resolution]['stateStyle'] ?? 'concept')
                    : null,
                'resolved_at'        => $this->formatDateTime($analysis['resolved_at'] ?? null),
                'rejected_reason'    => $analysis['rejected_reason'] ?? null,
                'secondary_findings' => $this->secondaryFindingsFor($analysis),
                'can_apply'          => $actionable,
                'can_reject'         => $actionable,
            ],
            'classification' => [
                'primary_type' => (string) ($record['primary_type'] ?? 'other'),
                'primary_type_label' => $this->primaryTypeLabelFor((string) ($record['primary_type'] ?? 'other')),
            ],
        ];
    }

    /**
     * `failure` pro stav 70: poslední selhaný běh (`status = 3`) přes
     * katalog hlášek. Bez řádku (nekonzistentní data) kategorie `unknown`.
     *
     * @return array<string, mixed>
     */
    private function buildFailure(int $messageId, AnalysisErrorPresenter $presenter): array
    {
        $failed = $this->db->fetchRow(
            'SELECT `id`, `analyzed_at`, `prompt_version`, `error_message` FROM `core_mail_message_analyses`'
            . ' WHERE `message` = %i AND `status` = %i'
            . ' ORDER BY `analyzed_at` DESC, `id` DESC LIMIT 1',
            $messageId, 3,
        );
        $info = $presenter->fromErrorMessage(
            isset($failed['error_message']) ? (string) $failed['error_message'] : null,
            isset($failed['prompt_version']) ? (string) $failed['prompt_version'] : null,
        );
        return $this->failurePayload($info, $failed ?? []);
    }

    /**
     * Tvar `failure` pro frontend: hláška z katalogu + čas a verze promptu
     * běhu (technické podrobnosti, sbalené).
     *
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    private function failurePayload(AnalysisErrorInfo $info, array $analysis): array
    {
        return $info->toArray() + [
            'analyzedAt'    => $this->formatDateTime($analysis['analyzed_at'] ?? null),
            'promptVersion' => isset($analysis['prompt_version']) ? (string) $analysis['prompt_version'] : null,
        ];
    }

    /** Buňka sloupce Chyba v tabu Analýzy: titulek, za pomlčkou případný detail. */
    private function failureCell(AnalysisErrorInfo $info): string
    {
        return $info->detail !== null && $info->detail !== ''
            ? $info->title . ' — ' . $info->detail
            : $info->title;
    }

    /**
     * Informativní hint dalších nálezů běhu (D7): pole `{type, note}`
     * z analysis_json, typ přeložený přes primaryTypes. Žádné entity,
     * žádný stav.
     *
     * @param array<string, mixed> $analysis
     * @return list<array{type: string, type_label: string, note: string}>
     */
    private function secondaryFindingsFor(array $analysis): array
    {
        $analysisJson = json_decode((string) ($analysis['analysis_json'] ?? ''), true);
        $findings = is_array($analysisJson) ? ($analysisJson['secondary_findings'] ?? null) : null;
        if (!is_array($findings)) {
            return [];
        }
        $out = [];
        foreach ($findings as $f) {
            if (!is_array($f)) {
                continue;
            }
            $type = trim((string) ($f['type'] ?? ''));
            $out[] = [
                'type' => $type,
                'type_label' => $this->primaryTypeLabelFor($type),
                'note' => trim((string) ($f['note'] ?? '')),
            ];
        }
        return $out;
    }

    /** Label typu z cfgItem `core.mail.primaryTypes` (fallback klíč). */
    private function primaryTypeLabelFor(string $type): string
    {
        $cfg = $this->config?->cfgItem('core.mail.primaryTypes');
        $entry = is_array($cfg) ? ($cfg[$type] ?? null) : null;
        return is_array($entry) ? (string) ($entry['name'] ?? $type) : $type;
    }

    /**
     * @return array<int, array{name: string, stateStyle: string, icon: ?string}>
     */
    private function loadAnalysisResolutions(): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfg = $this->config->cfgItem('core.mail.analysisResolutions');
        if ($cfg === null) {
            return [];
        }
        $out = [];
        foreach ($cfg as $key => $entry) {
            $out[(int) $key] = [
                'name' => (string) ($entry['name'] ?? $key),
                'stateStyle' => (string) ($entry['stateStyle'] ?? 'concept'),
                'icon' => $entry['icon'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Krátké shrnutí extrahovaného JSON pro list view ("Faktura č. X, 12 500 Kč, dodavatel Y").
     */
    private function summarizeExtractedJson(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        // Common path z faktury default profilu
        $fields = $decoded['fields'] ?? $decoded;
        if (!is_array($fields)) {
            return null;
        }
        $parts = [];
        if (!empty($fields['invoice_number'])) {
            $parts[] = $this->text('summaryNumber', 'no. {number}', ['number' => (string) $fields['invoice_number']]);
        }
        if (!empty($fields['total_amount'])) {
            $currency = (string) ($fields['currency'] ?? $this->text('defaultCurrency', 'CZK'));
            $parts[] = number_format((float) $fields['total_amount'], 2, ',', ' ') . ' ' . $currency;
        }
        $supplier = $fields['supplier']['name'] ?? null;
        if (is_string($supplier) && $supplier !== '') {
            $parts[] = $supplier;
        }
        return $parts === [] ? null : implode(', ', $parts);
    }

    private function buildRawSourceTab(array $record): array
    {
        $rawId = isset($record['raw_source_attachment']) && $record['raw_source_attachment'] !== null
            ? (int) $record['raw_source_attachment']
            : null;

        if ($rawId === null) {
            return [
                'type' => 'empty',
                'text' => $this->detailText(
                    'core.mail.viewerDetailLabels',
                    'originalMissing',
                    'The original .eml is not available (message entered manually).',
                ),
            ];
        }

        $raw = $this->db->fetchRow(
            'SELECT `id`, `name`, `file_name`, `file_size`, `mime_type`, `created`'
            . ' FROM `core_attachments_files` WHERE `id` = %i AND `is_deleted` = 0',
            $rawId,
        );

        if ($raw === null) {
            return [
                'type' => 'empty',
                'text' => $this->detailText('core.mail.viewerDetailLabels', 'originalDeleted', 'The original was deleted or is not available.'),
            ];
        }

        return [
            'type'   => 'properties',
            'groups' => [[
                'title' => $this->text('groupOriginalEml', 'Original .eml'),
                'items' => [
                    ['label' => $this->columnLabel('name', 'Name', 'core_attachments_files'), 'value' => (string) ($raw['name'] ?? $raw['file_name'])],
                    ['label' => $this->columnLabel('file_size', 'File size', 'core_attachments_files'), 'value' => $this->formatFileSize((int) ($raw['file_size'] ?? 0))],
                    ['label' => $this->columnLabel('mime_type', 'MIME type', 'core_attachments_files'), 'value' => (string) ($raw['mime_type'] ?? '')],
                    ['label' => $this->text('stored', 'Stored'), 'value' => $this->formatDateTime($raw['created'] ?? null)],
                ],
            ]],
        ];
    }

    // -------------------------------------------------------------------------
    // Private — formátovací helpery
    // -------------------------------------------------------------------------

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }

        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        $stateData = $cfg->getState($docState);
        return $stateData['stateStyle'] ?? 'concept';
    }

    /**
     * Název primárního typu pro štítek řádku a hlavičky — z cfgItem
     * `core.mail.primaryTypes`; bez konfigurace klíč typu (jako
     * `primaryTypeLabelFor()`), žádná druhá sada názvů v PHP.
     */
    private function resolvePrimaryTypeLabel(string $key): string
    {
        return $this->primaryTypeLabelFor($key);
    }

    /**
     * Partner zprávy pro zobrazení: jméno Osoby (`partner_full_name` z JOINu),
     * jinak snapshot `partner_name` z canonicalu (P7), jinak prázdný řetězec.
     *
     * @param array<string, mixed> $row
     */
    private function partnerLabel(array $row): string
    {
        $fullName = trim((string) ($row['partner_full_name'] ?? ''));
        if ($fullName !== '') {
            return $fullName;
        }
        return trim((string) ($row['partner_name'] ?? ''));
    }

    /**
     * „od: odesílatel" (t3, subtitle detailu), když t2 / podtitulek nese
     * partnera — celý vzor z katalogu, bez configu anglicky.
     */
    private function fromSender(string $sender): string
    {
        return $this->text('fromSender', 'from: {sender}', ['sender' => $sender]);
    }

    /**
     * Text vieweru z katalogu `core.mail.viewerDetailLabels` (sekce `texts`).
     *
     * @param array<string, scalar> $params
     */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }

    /**
     * Titulek řádku / detailu — předmět, nebo `ai_title` u generického /
     * prázdného předmětu a ručních zpráv (pravidlo D3).
     *
     * @param array<string, mixed> $row
     */
    private function displayTitle(array $row): string
    {
        return IncomingMessageTitle::display(
            (string) ($row['subject'] ?? ''),
            isset($row['ai_title']) ? (string) $row['ai_title'] : null,
            (int) ($row['source_type'] ?? 0),
            $this->genericPatterns(),
        );
    }

    /** @param array<string, mixed> $row */
    private function usesAiTitle(array $row): bool
    {
        return IncomingMessageTitle::usesAiTitle(
            (string) ($row['subject'] ?? ''),
            isset($row['ai_title']) ? (string) $row['ai_title'] : null,
            (int) ($row['source_type'] ?? 0),
            $this->genericPatterns(),
        );
    }

    /** @return list<string> */
    private function genericPatterns(): array
    {
        return $this->genericPatterns ??= IncomingMessageTitle::patternsFrom($this->config);
    }

    private function formatMailbox(array $record): string
    {
        $name = trim((string) ($record['mailbox_name'] ?? ''));
        $code = trim((string) ($record['mailbox_code'] ?? ''));
        if ($name !== '' && $code !== '') {
            return $name . ' (' . $code . ')';
        }
        return $name !== '' ? $name : $code;
    }

    private function formatRelativeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $ts = $this->parseDateTime($value);
        if ($ts === null) {
            return null;
        }

        $diff = time() - $ts;

        if ($diff < 60) {
            return $this->sharedText('justNow', 'just now');
        }
        if ($diff < 3600) {
            return $this->sharedText('agoMinutes', '{n} min ago', ['n' => (int) floor($diff / 60)]);
        }
        if ($diff < 86400) {
            return $this->sharedText('agoHours', '{n} h ago', ['n' => (int) floor($diff / 3600)]);
        }
        if ($diff < 2 * 86400) {
            return $this->sharedText('yesterdayAt', 'yesterday {time}', ['time' => date('H:i', $ts)]);
        }
        if ($diff < 7 * 86400) {
            return $this->sharedText('agoDays', '{n} d ago', ['n' => (int) floor($diff / 86400)]);
        }

        // Starší než týden → datum (plné, jako všude na obrazovce — #133 D73)
        return $this->formatDate($value);
    }

    private function parseDateTime(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_string($value)) {
            $ts = strtotime($value);
            return $ts !== false ? $ts : null;
        }
        return null;
    }

    private function firstBodyLine(mixed $body, int $maxLen): string
    {
        if (!is_string($body) || $body === '') {
            return '';
        }
        $lines = preg_split('/\R/', trim($body), 2);
        $first = is_array($lines) && $lines !== [] ? (string) $lines[0] : '';
        $first = trim($first);
        if (mb_strlen($first) > $maxLen) {
            $first = mb_substr($first, 0, $maxLen - 1) . '…';
        }
        return $first;
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1, ',', ' ') . ' kB';
        }
        return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' MB';
    }

    /** @param array<int, array{label: string, value: string}> $items */
    private function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
