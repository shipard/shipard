<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\DsUsers;

/**
 * Výsledek zpracování snímků identit ({@see DsUserMirror::apply()}).
 *
 * `plan` nese změny po vazbách: `ds_id`, id uživatele **hostingu** a druh
 * změny. O uživatelích zdrojů dat v něm nic není (#44 D1).
 */
final readonly class DsUserMirrorResult
{
    public const string CHANGE_ADD = 'add';
    public const string CHANGE_ROLE = 'role';
    public const string CHANGE_REMOVE = 'remove';

    /**
     * @param int $accepted počet zdrojů dat, jejichž snímek se uplatnil
     *   (nebo by se uplatnil — `dryRun`)
     * @param list<array{ds_id: string, user: int, change: string}> $plan
     */
    public function __construct(
        public bool $dryRun,
        public int $accepted,
        public array $plan,
    ) {
    }

    public function added(): int
    {
        return $this->count(self::CHANGE_ADD);
    }

    public function updated(): int
    {
        return $this->count(self::CHANGE_ROLE);
    }

    public function removed(): int
    {
        return $this->count(self::CHANGE_REMOVE);
    }

    private function count(string $change): int
    {
        return count(array_filter(
            $this->plan,
            static fn (array $item): bool => $item['change'] === $change,
        ));
    }
}
