<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\OperatingMode;

/**
 * Čisté funkce pro patchování DS `config/main.json` — agent hosting-sync
 * přes ně zapisuje `auth.providers` na nově založený DS (D3), `ds-create`,
 * `dataset-seed` a `ds-class` třídu dat (#126 D6), `ds-mode` režim zdroje
 * dat (#56 D11). Zápis na disk (atomicky
 * tmp + rename, chmod 0600, vlastník) dělá {@see MainConfigFile::patch} —
 * tady jen transformace pole kvůli testovatelnosti.
 */
final class MainConfigPatcher
{
    /** Nejvyšší délka účelu zdroje dat (`purpose`) ve znacích. */
    public const PURPOSE_MAX_LENGTH = 200;

    /**
     * Merge položky do `auth.providers` podle `id`: existující položka se
     * stejným id se nahradí, jinak se přidá na konec. Ostatní klíče configu
     * (vč. ostatních klíčů sekce `auth`) zůstávají beze změny.
     *
     * @param array<string, mixed> $config celý dekódovaný main.json
     * @param array<string, mixed> $provider položka auth.providers
     *        (id, label, issuer, clientId, autoLinkEmail, …) — bez
     *        clientSecret, ten patří do secrets/oidc-<id>.client-secret (#126 D1)
     * @return array<string, mixed>
     */
    public static function mergeAuthProvider(array $config, array $provider): array
    {
        $id = (string) ($provider['id'] ?? '');
        if ($id === '' || !preg_match('/^[a-z0-9-]+$/', $id)) {
            throw new \InvalidArgumentException("Auth provider 'id' must match [a-z0-9-]+, got '{$id}'");
        }
        // Pojistka #126 D1: tajemství do main.json nevrací žádný zapisovatel.
        if (array_key_exists('clientSecret', $provider)) {
            throw new \InvalidArgumentException(
                "Auth provider must not carry clientSecret — write it to secrets/oidc-{$id}.client-secret",
            );
        }

        $auth = is_array($config['auth'] ?? null) ? $config['auth'] : [];
        $providers = is_array($auth['providers'] ?? null) ? array_values($auth['providers']) : [];

        $replaced = false;
        foreach ($providers as $i => $existing) {
            if (is_array($existing) && (string) ($existing['id'] ?? '') === $id) {
                $providers[$i] = $provider;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $providers[] = $provider;
        }

        $auth['providers'] = $providers;
        $config['auth'] = $auth;

        return $config;
    }

    /**
     * Třída dat (#126 D6): nastaví `dataClass`, `origin` (kdo třídu nastavil —
     * `ds-create`, `ds-create --real-copy`, `dataset-seed <sada>`, `ds-class`)
     * a `dataClassChanged` (ISO 8601 v UTC, {@see \Shipard\Core\Config\DataSourceState::formatUtc})
     * a odebere zaniklý `ai.useServerConnection` (D9, U8) — prázdná sekce `ai`
     * zmizí, ostatní klíče `ai` zůstávají.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withDataClass(array $config, DataClass $class, string $origin, string $changedAt): array
    {
        $config['dataClass'] = $class->value;
        $config['origin'] = $origin;
        $config['dataClassChanged'] = $changedAt;

        if (is_array($config['ai'] ?? null)) {
            $ai = $config['ai'];
            unset($ai['useServerConnection']);
            if ($ai === []) {
                unset($config['ai']);
            } else {
                $config['ai'] = $ai;
            }
        }

        return $config;
    }

    /**
     * Účel zdroje dat (`purpose`): null nebo prázdný řetězec klíč odebere.
     * Hodnotu předem projde {@see normalizePurpose()}.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withPurpose(array $config, ?string $purpose): array
    {
        if ($purpose === null || $purpose === '') {
            unset($config['purpose']);
        } else {
            $config['purpose'] = $purpose;
        }
        return $config;
    }

    /**
     * Režim zdroje dat (`operatingMode`, #56 D11) — **jediný zápis režimu**.
     * Zkušební režim a převod klíč zapíší, ostrý režim ho odebere (v
     * `main.json` se nedrží). Vždy odebere starší zápisy `conversion`
     * a `enableReset` a zapíše `operatingModeChanged` (ISO 8601 v UTC,
     * {@see \Shipard\Core\Config\DataSourceState::formatUtc}) — čas zůstává
     * i v ostrém režimu, kde říká, odkdy zdroj dat ostře běží.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withOperatingMode(array $config, OperatingMode $mode, string $changedAt): array
    {
        $value = $mode->configValue();
        if ($value === null) {
            unset($config[OperatingMode::CONFIG_KEY]);
        } else {
            $config[OperatingMode::CONFIG_KEY] = $value;
        }
        unset($config[OperatingMode::LEGACY_CONVERSION_KEY], $config['enableReset']);
        $config[OperatingMode::CHANGED_KEY] = $changedAt;
        return $config;
    }

    /**
     * Krok 0 `ds-upgrade`: starší zápis režimu převodu `"conversion": true`
     * přepíše na `operatingMode`. Jen když `operatingMode` chybí a starý klíč
     * je přesně `true` — jinak vrací konfiguraci **beze změny** (druhý běh
     * nic nemění; `enableReset` bez režimu převodu se nepřevádí).
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withLegacyConversionMigrated(array $config, string $changedAt): array
    {
        if (array_key_exists(OperatingMode::CONFIG_KEY, $config)
            || ($config[OperatingMode::LEGACY_CONVERSION_KEY] ?? null) !== true
        ) {
            return $config;
        }
        return self::withOperatingMode($config, OperatingMode::Conversion, $changedAt);
    }

    /**
     * Pojistka odchozí pošty zdroje dat (`mail.safety`, #191 D32): `null`
     * sekci odebere, jinak ji zapíše, jak přišla — ověřuje ji volající
     * (`MailSafetyConfig::dataSourceSection()`). Mění jen klíč `safety`;
     * `mail.relay` a ostatní klíče sekce `mail` zůstávají, prázdná sekce
     * `mail` se v `main.json` nedrží.
     *
     * @param array<string, mixed> $config
     * @param ?array<string, mixed> $section
     * @return array<string, mixed>
     */
    public static function withMailSafety(array $config, ?array $section): array
    {
        $mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];
        if ($section === null) {
            unset($mail['safety']);
        } else {
            $mail['safety'] = $section;
        }

        if ($mail === []) {
            unset($config['mail']);
        } else {
            $config['mail'] = $mail;
        }
        return $config;
    }

    /**
     * Časová zóna zdroje dat (`timeZone`, #179 D2). Jméno ověřuje volající
     * ({@see \Shipard\Core\Time\DataSourceTimeZone::isValid()}) — tady jen
     * zápis klíče.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withTimeZone(array $config, string $timeZone): array
    {
        $config['timeZone'] = $timeZone;
        return $config;
    }

    /**
     * Která sada ve zdroji dat je (`dataset`, #103 F6b D59): `null` klíč
     * odebere, jinak zapíše přesně `{name, hash, seededAt}` — hash obsahu
     * sady počítá `EvalRunStore::datasetHash()` (stejně jako v souboru
     * výsledků `ai-eval`). Píše `dataset-seed` po úspěšném seedu, maže na
     * začátku resetu a při `--no-reset`; na třídu dat ani `origin` nesahá.
     *
     * @param array<string, mixed> $config
     * @param array{name: string, hash: string, seededAt: string}|null $dataset
     * @return array<string, mixed>
     */
    public static function withDataset(array $config, ?array $dataset): array
    {
        if ($dataset === null) {
            unset($config['dataset']);
            return $config;
        }
        $config['dataset'] = [
            'name' => (string) $dataset['name'],
            'hash' => (string) $dataset['hash'],
            'seededAt' => (string) $dataset['seededAt'],
        ];
        return $config;
    }

    /**
     * Zdroj dat po resetu sadu nedrží (#56 D11, U9): odebere `dataset`
     * a původ `dataset-seed <sada>` přepíše na `ds-reset` — z původu by se
     * jinak název sady dál odvozoval. Jiný původ, třída dat ani účel se
     * nemění; `dataset-seed` si po svém resetu obojí zapíše znovu.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withDatasetForgotten(array $config): array
    {
        unset($config['dataset']);
        if (is_string($config['origin'] ?? null) && str_starts_with($config['origin'], 'dataset-seed ')) {
            $config['origin'] = 'ds-reset';
        }
        return $config;
    }

    /**
     * Přímo zapnuté moduly zdroje dat (`modules`, #170 D5): zapíše seznam
     * přesně v daném pořadí — volající (`shpd-ds ds-module`) nový modul
     * přidává na konec a odebíraný vynechává. Ostatní klíče i pozice klíče
     * `modules` zůstávají.
     *
     * @param array<string, mixed> $config
     * @param array<int, mixed> $modules ID modulů; jiný typ, neplatný tvar
     *        nebo opakované ID je chyba
     * @return array<string, mixed>
     * @throws \InvalidArgumentException
     */
    public static function withModules(array $config, array $modules): array
    {
        $list = [];
        foreach ($modules as $moduleId) {
            if (!is_string($moduleId) || !preg_match('/^[a-z][a-z0-9]*\.[a-z][a-zA-Z0-9]*$/', $moduleId)) {
                throw new \InvalidArgumentException(
                    'modules must be a list of module ids (<group>.<module>), got '
                    . json_encode($moduleId, JSON_UNESCAPED_UNICODE),
                );
            }
            if (in_array($moduleId, $list, true)) {
                throw new \InvalidArgumentException("Module '{$moduleId}' is listed twice in modules");
            }
            $list[] = $moduleId;
        }
        $config['modules'] = $list;
        return $config;
    }

    /**
     * Jediná validace účelu pro `ds-create`, `ds-class` i vývojářský dashboard:
     * trim, jeden řádek bez řídicích znaků, nejvýš PURPOSE_MAX_LENGTH znaků.
     * Prázdný výsledek je dovolený (= bez účelu; volající ho přes
     * {@see withPurpose()} odebere).
     *
     * @throws \InvalidArgumentException věta pro uživatele
     */
    public static function normalizePurpose(string $raw): string
    {
        $purpose = trim($raw);
        if (preg_match('/\p{Cc}/u', $purpose) !== 0) {
            throw new \InvalidArgumentException('Purpose must be a single line without control characters.');
        }
        if (mb_strlen($purpose) > self::PURPOSE_MAX_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf('Purpose is too long (max %d characters).', self::PURPOSE_MAX_LENGTH)
            );
        }
        return $purpose;
    }

}
