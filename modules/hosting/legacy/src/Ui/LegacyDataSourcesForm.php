<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Ui;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\TableForm;
use Shipard\Module\Hosting\Legacy\LegacySystems;

/**
 * Formulář starého zdroje dat (#191 D22, docs/hosting.md §5.3c). Systém
 * a `source_id` se po založení nemění (hlídá dokument), poštovní klíč je
 * citlivé pole — data ho nikdy nenesou, prázdný submit hodnotu nemění,
 * zadaná hodnota klíč nahradí a zruší potvrzení nasazení.
 */
class LegacyDataSourcesForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $systems = LegacySystems::fromConfig($this->config);

        $basic = $this->tab('basic', 'Základní údaje')
            ->section('Identifikace')
                ->col()
                    ->select('system', options: $systems->options(), required: true, readOnly: !$isNew)
                    ->input('source_id', required: true, readOnly: !$isNew, hint: 'ID zdroje dat ve starém systému. Po založení se nemění.')
                    ->input('name', required: true)
                    ->input('web_id', hint: 'Slug pro poštovní adresy (3–50 znaků, malá písmena a číslice). Prázdné = jen ID a aliasy.')
                    ->input('aliases', hint: 'Další poštovní klíče oddělené čárkou (bývalé slugy, číselné gid).')
            ->section('Umístění')
                ->col()
                    ->input('url_app', required: true, hint: 'https:// adresa aplikace starého systému — sem router pošle poštu.')
                    ->input('source_server')
            ->section('Správce')
                ->col()
                    ->input('admin_name')
                    ->input('admin_email')
            ->section('Pošta')
                ->col()
                    ->input(
                        'mail_token',
                        placeholder: '●●●●●● (zadat pro změnu)',
                        hint: 'Poštovní klíč starého zdroje dat (shpd_mr_…). Běžně ho vyrobí hosting-legacy-mail-keys generate; ruční zadání zruší potvrzení nasazení.',
                        inputType: 'password',
                    )
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Starý zdroj dat',
            titleNew: 'Nový starý zdroj dat',
            tabs: [$basic],
        );
    }

    /** @return list<string> */
    public function getEditableSensitiveColumns(): array
    {
        return ['mail_token'];
    }
}
