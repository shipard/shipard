<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Výsledek provedené akce záznamu (#172 D14): zpráva pro uživatele
 * a úroveň. Frontend ji ukáže jako oznámení a vždy obnoví detail i seznam.
 *
 * Výsledek smí nést **obsah** (#220 D7) — seznam bloků sdíleného obsahu
 * (`DetailContent::SHARED_TYPES`, #194). S obsahem frontend výsledek
 * neoznámí, ale ukáže v okně: zpráva jako hláška podle úrovně, pod ní
 * bloky (blok `code` s `copy` má tlačítko Kopírovat). Je to místo pro to,
 * co se ukazuje jednou — okno po zavření obsah zahodí a server ho nikam
 * neloguje. Výsledek další akci nespouští: blok `actions` do něj nepatří.
 *
 * Blok mimo kontrakt je výjimka už při složení výsledku — obsah se nikdy
 * tiše nezahodí. Text výjimky obsah bloku nenese.
 */
final class RecordActionResult
{
    public const string SUCCESS = 'success';
    public const string INFO = 'info';
    public const string WARNING = 'warning';

    public const array LEVELS = [self::SUCCESS, self::INFO, self::WARNING];

    /** @param list<array<string, mixed>> $content bloky sdíleného obsahu */
    public function __construct(
        public readonly string $message,
        public readonly string $level = self::SUCCESS,
        public readonly array $content = [],
    ) {
        if (trim($message) === '') {
            throw new \InvalidArgumentException('Record action result needs a message');
        }
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException(
                "Record action result level '{$level}' is not one of: " . implode(', ', self::LEVELS),
            );
        }
        self::assertContent($content);
    }

    public static function success(string $message): self
    {
        return new self($message, self::SUCCESS);
    }

    public static function info(string $message): self
    {
        return new self($message, self::INFO);
    }

    public static function warning(string $message): self
    {
        return new self($message, self::WARNING);
    }

    /**
     * Tentýž výsledek s obsahem pro okno výsledku.
     *
     * @param list<array<string, mixed>> $content bloky sdíleného obsahu
     */
    public function withContent(array $content): self
    {
        return new self($this->message, $this->level, $content);
    }

    /** @return array{message: string, level: string, content?: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $data = ['message' => $this->message, 'level' => $this->level];
        if ($this->content !== []) {
            $data['content'] = $this->content;
        }

        return $data;
    }

    /**
     * Bloky obsahu podle kontraktu sdíleného obsahu — stejná pravidla jako
     * u stránky modulu (`PageContract`), navíc bez bloku `actions`.
     *
     * @param array<mixed> $content
     */
    private static function assertContent(array $content): void
    {
        if (!array_is_list($content)) {
            throw new \InvalidArgumentException('Record action result content must be a list of blocks');
        }
        foreach ($content as $idx => $block) {
            $where = "Record action result content[{$idx}]";
            if (!is_array($block)) {
                throw new \InvalidArgumentException("{$where} must be an array");
            }
            $unshared = DetailContent::unsharedTypes($block);
            if ($unshared !== []) {
                throw new \InvalidArgumentException(
                    "{$where} uses type '{$unshared[0]}' (allowed: " . implode(', ', DetailContent::SHARED_TYPES) . ')',
                );
            }
            if (in_array('actions', DetailContent::types($block), true)) {
                throw new \InvalidArgumentException("{$where} uses type 'actions' — a result does not start another action");
            }
            $problems = DetailContent::blockProblems($block);
            if ($problems !== []) {
                throw new \InvalidArgumentException("{$where}: {$problems[0]}");
            }
        }
    }
}
