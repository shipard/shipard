<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Dibi\UniqueConstraintViolationException;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Tasks\Core\Timeline\TimelineWriter;

/**
 * Úkol (#199): validace, pořadové číslo a zápis událostí do časové osy.
 *
 * Události zapisuje jen tento dokument (D14) — změna řešitele, termínu
 * a stavu, v tomto pořadí; úprava názvu a popisu osu nemění. Všechno, co
 * dokument zapisuje mimo vlastní řádek, jde v `afterPersist`, tedy uvnitř
 * transakce uložení: číslo nového úkolu (D15), komentář předaný s uložením
 * (D16) a události.
 *
 * Komentář spolu s přechodem stavu („Komentovat a uzavřít“) předává služba
 * `TaskComments` klíčem {@see COMMENT_KEY} — komentář i událost uzavření
 * tak vzniknou v jedné transakci, nebo ani jedno.
 */
class TaskDocument extends Document
{
    public const TABLE = 'tasks_core_tasks';

    /** Virtuální klíč dat: text komentáře zapsaného spolu s uložením úkolu. */
    public const COMMENT_KEY = '_comment';

    public const STATE_OPEN        = 10;
    public const STATE_RESOLVED    = 40;
    public const STATE_NOT_PLANNED = 70;

    private const USERS_TABLE = 'core_system_users';

    private bool $isInsert = false;

    private ?string $pendingComment = null;

    /** @var list<array{event: string, data: array<string, int|string>|null}> */
    private array $pendingEvents = [];

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();
        $taskId = (int) ($data['id'] ?? 0);

        // Částečné uložení existujícího úkolu název nést nemusí.
        if ($taskId <= 0 || array_key_exists('title', $data)) {
            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                $result->addError('title', 'Název je povinný', 'required');
            } elseif (mb_strlen($title) > 200) {
                $result->addError('title', 'Název může mít maximálně 200 znaků', 'invalid');
            }
        }

        if (!empty($data['due_date']) && self::dateKey($data['due_date']) === null) {
            $result->addError('due_date', 'Neplatný termín', 'invalid');
        }

        // Řešitel: aktivní uživatel, nebo nikdo. Hodnota, kterou úkol už má,
        // projde i u uživatele mezitím vypnutého — jinak by úkol nešel uložit.
        if (array_key_exists('assignee', $data)) {
            $assignee = self::userId($data['assignee']);
            if ($assignee !== null
                && ($taskId <= 0 || $this->storedAssignee($taskId) !== $assignee)
                && !$this->isAssignableUser($assignee)
            ) {
                $result->addError('assignee', 'Řešitel musí být aktivní uživatel', 'invalid');
            }
        }

        return $result;
    }

    /** Nový úkol nabízí jen založení — přechody stavů až u uloženého (D12). */
    public function filterStateTransitions(array $transitions, array $row): array
    {
        return empty($row['id']) ? [] : $transitions;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        $this->isInsert       = $originalData === null;
        $this->pendingComment = null;
        $this->pendingEvents  = [];

        // Úkol vzniká vždy otevřený (D4) — před detekcí přechodu, aby
        // založení nikdy nevypadalo jako uzavření.
        if ($this->isInsert) {
            $data['docState'] = self::STATE_OPEN;
        }
        $this->trackStateChange($data, $originalData);

        if (array_key_exists(self::COMMENT_KEY, $data)) {
            $comment = trim((string) $data[self::COMMENT_KEY]);
            $this->pendingComment = $comment !== '' ? $comment : null;
            unset($data[self::COMMENT_KEY]);
        }

        // Číslo přiděluje jen afterPersist a pak se nemění.
        if ($this->isInsert) {
            unset($data['number']);
        } elseif (array_key_exists('number', $data)) {
            $data['number'] = $originalData['number'] ?? null;
        }

        $this->trackAssignee($data, $originalData);
        $this->trackDueDate($data, $originalData);
        $this->trackState($data);

        $now = date('Y-m-d H:i:s');
        $data['modified'] = $now;
        if ($this->isInsert && empty($data['created'])) {
            $data['created'] = $now;
        }
    }

    public function afterPersist(array $data): void
    {
        $comment = $this->pendingComment;
        $events  = $this->pendingEvents;
        $this->pendingComment = null;
        $this->pendingEvents  = [];

        $taskId = (int) ($data['id'] ?? 0);
        if ($taskId <= 0) {
            return;
        }

        if ($this->isInsert) {
            $this->assignNumber($taskId);
        }
        if ($comment !== null) {
            $this->writeComment($taskId, $comment);
        }
        foreach ($events as $event) {
            $this->writeEvent($taskId, $event['event'], $event['data']);
        }
    }

    // ── Rozdíly proti uloženému úkolu ───────────────────────────────────────

    /** Řešitel vyplněný při založení je také přiřazení. */
    private function trackAssignee(array &$data, ?array $originalData): void
    {
        if (!array_key_exists('assignee', $data)) {
            return;
        }
        $new = self::userId($data['assignee']);
        $old = $originalData !== null ? self::userId($originalData['assignee'] ?? null) : null;
        $data['assignee'] = $new;

        if ($new === $old) {
            return;
        }
        $this->pendingEvents[] = $new !== null
            ? ['event' => TimelineWriter::EVENT_ASSIGNED, 'data' => ['assignee' => $new]]
            : ['event' => TimelineWriter::EVENT_UNASSIGNED, 'data' => null];
    }

    /** Termín zadaný při založení událost není — je vidět v údajích úkolu. */
    private function trackDueDate(array &$data, ?array $originalData): void
    {
        if (!array_key_exists('due_date', $data)) {
            return;
        }
        if ($data['due_date'] === '') {
            $data['due_date'] = null;
        }
        if ($originalData === null) {
            return;
        }
        $new = self::dateKey($data['due_date']);
        $old = self::dateKey($originalData['due_date'] ?? null);
        if ($new === $old) {
            return;
        }
        $this->pendingEvents[] = $new !== null
            ? ['event' => TimelineWriter::EVENT_DUE_DATE, 'data' => ['dueDate' => $new]]
            : ['event' => TimelineWriter::EVENT_DUE_DATE_CLEARED, 'data' => null];
    }

    /** Uzavření nastaví `closed_at`, znovuotevření ho vymaže. */
    private function trackState(array &$data): void
    {
        if ($this->stateTransition === null || $this->stateTransition['old'] === 0) {
            return;
        }
        switch ($this->stateTransition['new']) {
            case self::STATE_RESOLVED:
                $data['closed_at'] = date('Y-m-d H:i:s');
                $this->pendingEvents[] = ['event' => TimelineWriter::EVENT_RESOLVED, 'data' => null];
                break;
            case self::STATE_NOT_PLANNED:
                $data['closed_at'] = date('Y-m-d H:i:s');
                $this->pendingEvents[] = ['event' => TimelineWriter::EVENT_NOT_PLANNED, 'data' => null];
                break;
            case self::STATE_OPEN:
                $data['closed_at'] = null;
                $this->pendingEvents[] = ['event' => TimelineWriter::EVENT_REOPENED, 'data' => null];
                break;
        }
    }

    // ── Pořadové číslo (D15) ────────────────────────────────────────────────

    /**
     * Nejvyšší číslo + 1. Zamykající čtení souběžná založení řadí za sebe;
     * unikátní index je pojistka — při kolizi se výpočet jednou zopakuje,
     * podruhé uložení selže.
     */
    private function assignNumber(int $taskId): void
    {
        try {
            $this->storeNumber($taskId, $this->nextNumber());
        } catch (UniqueConstraintViolationException) {
            $this->storeNumber($taskId, $this->nextNumber());
        }
    }

    protected function nextNumber(): int
    {
        return (int) $this->connection()->fetchSingle(
            'SELECT COALESCE(MAX([number]), 0) + 1 FROM %n FOR UPDATE',
            self::TABLE,
        );
    }

    protected function storeNumber(int $taskId, int $number): void
    {
        $this->connection()->query(
            'UPDATE %n SET [number] = %i WHERE [id] = %i',
            self::TABLE,
            $number,
            $taskId,
        );
    }

    // ── Zápisy a čtení mimo vlastní řádek (švy pro testy) ───────────────────

    protected function writeComment(int $taskId, string $text): void
    {
        TimelineWriter::comment($this->connection(), $taskId, $text);
    }

    /** @param array<string, int|string>|null $data */
    protected function writeEvent(int $taskId, string $event, ?array $data): void
    {
        TimelineWriter::event($this->connection(), $taskId, $event, $data);
    }

    protected function storedAssignee(int $taskId): ?int
    {
        return self::userId($this->connection()->fetchSingle(
            'SELECT [assignee] FROM %n WHERE [id] = %i',
            self::TABLE,
            $taskId,
        ));
    }

    protected function isAssignableUser(int $userId): bool
    {
        return (int) $this->connection()->fetchSingle(
            'SELECT COUNT(*) FROM %n WHERE [id] = %i AND [is_active] = 1 AND [is_system] = 0',
            self::USERS_TABLE,
            $userId,
        ) > 0;
    }

    private function connection(): \Dibi\Connection
    {
        if ($this->db === null) {
            throw new \LogicException('TaskDocument needs a database connection');
        }
        return $this->db;
    }

    // ── Normalizace hodnot před porovnáním ──────────────────────────────────

    /** Id uživatele, nebo `null` — prázdný řetězec a nula znamenají „nikdo“. */
    public static function userId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Datum jako `Y-m-d`; `null` pro prázdnou a nečitelnou hodnotu. */
    public static function dateKey(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
    }
}
