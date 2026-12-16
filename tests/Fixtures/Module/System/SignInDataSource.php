<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\System;

use Shipard\Core\Config\DataSourceConfig;

/**
 * Konfigurace zdroje dat s politikou přihlášení pro testy detailu
 * uživatele a akce Odpojit účet (#44): dočasný adresář s `main.json`
 * a tajemstvím poskytovatelů (hodnoty zjevně falešné).
 */
final class SignInDataSource
{
    public const string ISSUER = 'https://idp.example.com/realm';

    /** @var list<string> */
    private static array $dirs = [];

    /** @param array<string, string> $providers id → název; prázdné = zdroj dat bez poskytovatele */
    public static function config(array $providers = ['firma' => 'Firemní účet']): DataSourceConfig
    {
        $dir = sys_get_temp_dir() . '/shpd-signin-test-' . uniqid('', true);
        mkdir($dir . '/config', 0755, true);
        mkdir($dir . '/secrets', 0700);
        self::$dirs[] = $dir;

        $list = [];
        foreach ($providers as $id => $label) {
            $list[] = ['id' => $id, 'label' => $label, 'issuer' => self::ISSUER, 'clientId' => 'cid'];
            file_put_contents($dir . '/secrets/oidc-' . $id . '.client-secret', 'fake-secret');
        }
        file_put_contents($dir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-01-01 00:00:00',
            'auth'          => ['local' => true, 'providers' => $list],
        ]));

        return new DataSourceConfig($dir);
    }

    /** Úklid dočasných adresářů — volat v `tearDown()`. */
    public static function cleanUp(): void
    {
        foreach (self::$dirs as $dir) {
            foreach (['/config/main.json', ...array_map(
                static fn (string $f): string => '/secrets/' . basename($f),
                glob($dir . '/secrets/*') ?: [],
            )] as $file) {
                @unlink($dir . $file);
            }
            @rmdir($dir . '/config');
            @rmdir($dir . '/secrets');
            @rmdir($dir);
        }
        self::$dirs = [];
    }
}
