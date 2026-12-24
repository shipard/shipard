<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Actions;

use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\ButtonDocument;
use Shipard\Module\Economy\Pos\GroupDocument;
use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Akce **Převzít tlačítka** na kase v Konceptu a V opravě (#222 D5, U10):
 * dialog s výběrem zdrojové kasy, její skupiny s tlačítky se **přidají za
 * stávající** — nic se nepřepisuje ani nemaže, vazba mezi kasami nevzniká.
 * Opakované převzetí skupiny zdvojí; dialog to řekne, když kasa už skupiny má.
 *
 * Zapisuje cestou dokumentů skupiny a tlačítka v jedné transakci: pořadí,
 * pravidla i zámek podle stavu kasy jsou tytéž jako ve formuláři a chyba
 * uprostřed nezapíše nic. Tlačítko, které by dnes založit nešlo (U9 —
 * {@see ButtonAvailability}), se nepřevezme a výsledek řekne kolik a proč.
 */
class CopyButtonsAction implements RecordAction
{
    private const string FIELD = 'source';
    private const string NOTICE = 'duplicates';

    /** @var array<int, array<int, array{name: string, groups: int, buttons: int}>> zdroje podle cílové kasy */
    private array $sourcesMemo = [];

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        if (!in_array((int) ($record['docState'] ?? 0), RegisterDocument::EDITABLE_STATES, true)) {
            return false;
        }
        return $this->sourcesOf($context, (int) ($record['id'] ?? 0)) !== [];
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $texts = Texts::of($context->config);
        $registerId = (int) ($record['id'] ?? 0);

        $options = [];
        foreach ($this->sourcesOf($context, $registerId) as $id => $source) {
            $options[] = [
                'value' => $id,
                'label' => $texts->t('copy.option', '{name} — groups: {groups}, buttons: {buttons}', $source),
            ];
        }

        $fields = [RecordActionField::select(
            self::FIELD,
            $texts->t('copy.source', 'Copy from register'),
            $options,
            required: true,
            default: count($options) === 1 ? $options[0]['value'] : null,
        )];
        $own = $this->ownGroupCount($context, $registerId);
        if ($own > 0) {
            $fields[] = RecordActionField::notice(self::NOTICE, $texts->t(
                'copy.duplicates',
                'The register already has groups ({count}). Copied groups are added after them — copying the same register again doubles them.',
                ['count' => $own],
            ));
        }

        return new RecordActionDescriptor(
            $texts->t('copy.label', 'Copy buttons'),
            icon: 'copy',
            dialog: new RecordActionDialog(
                $texts->t('copy.title', 'Copy buttons from another register'),
                $fields,
                intro: $texts->t('copy.intro', 'Groups with their buttons are added after the existing ones. Nothing is overwritten or deleted.'),
                submitLabel: $texts->t('copy.label', 'Copy buttons'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $texts = Texts::of($context->config);
        $registerId = (int) ($record['id'] ?? 0);
        $sourceId = (int) $input->value(self::FIELD);

        if (!isset($this->sourcesOf($context, $registerId)[$sourceId])) {
            throw RecordActionValidationException::field(
                self::FIELD,
                $texts->t('copy.sourceGone', 'This register has no groups to copy.'),
            );
        }
        $groups = $this->loadGroups($context, $sourceId);

        $availability = $this->availability($context);
        $items = [];
        foreach ($groups as $group) {
            array_push($items, ...array_column($group['buttons'], 'item'));
        }
        $availability->preload($items);

        $groupGateway = $this->gateway(GroupDocument::TABLE, $context);
        $buttonGateway = $this->gateway(ButtonDocument::TABLE, $context);
        $copied = 0;
        /** @var array<string, int> $skipped důvod → počet nepřevzatých tlačítek */
        $skipped = [];

        $this->transaction($context, function () use (
            $groups, $registerId, $availability, $groupGateway, $buttonGateway, $texts, &$copied, &$skipped,
        ): void {
            foreach ($groups as $group) {
                $groupId = $this->save($groupGateway, [
                    GroupDocument::REGISTER_COLUMN => $registerId,
                    'name'                         => $group['name'],
                ], $group['name'], $texts);

                foreach ($group['buttons'] as $button) {
                    $ask = (string) ($button['ask'] ?? ButtonDocument::ASK_NONE);
                    $reason = $availability->of((int) $button['item'], $ask)->reason;
                    if ($reason !== null) {
                        $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                        continue;
                    }
                    $this->save($buttonGateway, [
                        ButtonDocument::GROUP_COLUMN => $groupId,
                        'item'                       => (int) $button['item'],
                        'label'                      => $button['label'] ?? null,
                        'color'                      => (string) ($button['color'] ?? ButtonDocument::COLOR_DEFAULT),
                        'ask'                        => $ask,
                    ], $group['name'], $texts);
                    $copied++;
                }
            }
        });

        $counts = ['groups' => count($groups), 'buttons' => $copied];
        if ($skipped === []) {
            return RecordActionResult::success($texts->t('copy.done', 'Copied groups: {groups}, buttons: {buttons}.', $counts));
        }
        $reasons = [];
        foreach ($skipped as $reason => $count) {
            $reasons[] = ButtonAvailability::reasonLabel($texts, $reason) . " ({$count}×)";
        }
        return RecordActionResult::warning($texts->t(
            'copy.doneSkipped',
            'Copied groups: {groups}, buttons: {buttons}. Buttons not copied: {skipped} — {reasons}.',
            $counts + ['skipped' => array_sum($skipped), 'reasons' => implode(', ', $reasons)],
        ));
    }

    /**
     * Uloží řádek cestou dokumentu a vrátí jeho id; neúspěch je výjimka —
     * transakce se vrátí celá a nepřevezme se nic.
     *
     * @param array<string, mixed> $data
     */
    private function save(TableGateway $gateway, array $data, string $groupName, Texts $texts): int
    {
        $result = $gateway->saveDocument($data);
        if (!$result->isSuccess()) {
            $errors = $result->getValidation()?->getErrors() ?? [];
            throw RecordActionValidationException::form($texts->t(
                'copy.failed',
                'Nothing was copied — group {group}: {reason}',
                ['group' => $groupName, 'reason' => $errors !== [] ? $errors[0]->message : (string) $result->getErrorMessage()],
            ));
        }
        return (int) ($result->getData()['id'] ?? 0);
    }

    /** @return array<int, array{name: string, groups: int, buttons: int}> */
    private function sourcesOf(RecordActionContext $context, int $registerId): array
    {
        return $this->sourcesMemo[$registerId] ??= $this->sources($context, $registerId);
    }

    /**
     * Ostatní kasy mimo koš, které mají aspoň jednu skupinu — jedním dotazem,
     * v pořadí seznamu kas (šev pro testy).
     *
     * @return array<int, array{name: string, groups: int, buttons: int}> id kasy → název a počty
     */
    protected function sources(RecordActionContext $context, int $registerId): array
    {
        $out = [];
        foreach ($context->db->fetchAll(
            'SELECT r.`id`, r.`name`, COUNT(DISTINCT g.`id`) AS group_count, COUNT(b.`id`) AS button_count'
            . ' FROM `' . RegisterDocument::TABLE . '` r'
            . ' JOIN `' . GroupDocument::TABLE . '` g ON g.`register` = r.`id`'
            . ' LEFT JOIN `' . ButtonDocument::TABLE . '` b ON b.`button_group` = g.`id`'
            . ' WHERE r.`id` <> %i AND r.`docState` <> %i'
            . ' GROUP BY r.`id`, r.`name`, r.`sort_order`'
            . ' ORDER BY r.`sort_order` ASC, r.`name` ASC, r.`id` ASC',
            $registerId,
            RegisterDocument::STATE_TRASH,
        ) as $row) {
            $out[(int) $row['id']] = [
                'name'    => (string) $row['name'],
                'groups'  => (int) $row['group_count'],
                'buttons' => (int) $row['button_count'],
            ];
        }
        return $out;
    }

    /** Počet skupin cílové kasy (šev pro testy). */
    protected function ownGroupCount(RecordActionContext $context, int $registerId): int
    {
        return (int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM `' . GroupDocument::TABLE . '` WHERE `register` = %i',
            $registerId,
        );
    }

    /**
     * Skupiny zdrojové kasy s tlačítky v pořadí, jak je kasa má — dvěma
     * dotazy (šev pro testy).
     *
     * @return list<array{name: string, buttons: list<array{item: int, label: ?string, color: string, ask: string}>}>
     */
    protected function loadGroups(RecordActionContext $context, int $sourceId): array
    {
        $groups = [];
        foreach ($context->db->fetchAll(
            'SELECT `id`, `name` FROM `' . GroupDocument::TABLE . '` WHERE `register` = %i ORDER BY `order_pos` ASC, `id` ASC',
            $sourceId,
        ) as $row) {
            $groups[(int) $row['id']] = ['name' => (string) $row['name'], 'buttons' => []];
        }
        if ($groups === []) {
            return [];
        }
        foreach ($context->db->fetchAll(
            'SELECT `button_group`, `item`, `label`, `color`, `ask` FROM `' . ButtonDocument::TABLE . '`'
            . ' WHERE `button_group` IN %in ORDER BY `order_pos` ASC, `id` ASC',
            array_keys($groups),
        ) as $row) {
            $groups[(int) $row['button_group']]['buttons'][] = [
                'item'  => (int) $row['item'],
                'label' => $row['label'] !== null ? (string) $row['label'] : null,
                'color' => (string) $row['color'],
                'ask'   => (string) $row['ask'],
            ];
        }
        return array_values($groups);
    }

    /** Prodejnost položek k dnešku (šev pro testy). */
    protected function availability(RecordActionContext $context): ButtonAvailability
    {
        if ($context->config === null) {
            throw new \LogicException('Copy buttons: the action needs the data source configuration.');
        }
        return ButtonAvailability::create($context->db, $context->config, $context->dsConfig, new SettingsStore($context->db), date('Y-m-d'));
    }

    /**
     * Gateway bez vlastní transakce — transakci drží akce (šev pro testy).
     * Bez registru dokumentů by řádky vznikly mimo pravidla a zámky, proto
     * je jeho chybění chyba, ne tichý zápis.
     */
    protected function gateway(string $table, RecordActionContext $context): TableGateway
    {
        if ($context->documents === null || $context->config === null || $context->dsConfig === null) {
            throw new \LogicException('Copy buttons: the action needs the document registry and configuration.');
        }
        return TransactionlessTableGateway::forTable(
            $table,
            $context->db->getDibiConnection(),
            $context->documents,
            $context->config,
            $context->dsConfig,
            $context->tables,
            $context->dispatcher,
        );
    }

    /** Jedna transakce pro celé převzetí (šev pro testy). */
    protected function transaction(RecordActionContext $context, callable $work): void
    {
        NestedTransaction::run($context->db->getDibiConnection(), $work);
    }
}
