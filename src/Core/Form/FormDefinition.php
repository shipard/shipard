<?php

declare(strict_types=1);

namespace Shipard\Core\Form;

class FormDefinition
{
    /**
     * @param FormTab[] $tabs
     * @param list<array{label: string, value: string}> $liveSummary Živé
     *        součty nad obsahem formuláře (pruh mezi tab-barem a validačním
     *        bannerem). Na rozdíl od `$headerInfo` (uložený stav, klient ho
     *        drží z loadu) se sestavují z aktuálních `$data` při každém
     *        buildFormDefinition — load i recalculate — takže odrážejí
     *        neuložený stav. Volitelné a generické; první uživatel
     *        `DocRowsForm` (Základ · DPH · Celkem řádku dokladu, #71).
     *        Prázdné = klient nic nerenderuje.
     * @param ?string $createLabel Popisek hlavního tlačítka u **nového**
     *        záznamu místo obecného Uložit / Přidat (#199 U11) — hotový
     *        text v jazyce formuláře. `null` = obecný popisek.
     * @param bool $closeOnCreate Po úspěšném založení záznamu se formulář
     *        zavře a volající dostane nový záznam (viewer ho vybere);
     *        „Přidat a pokračovat“ se u takového formuláře nenabízí.
     * @param ?bool $attachmentPreview Náhled přílohy vedle polí formuláře
     *        (#202 D165, U9): `null` = podle toho, jestli definice má tab
     *        Přílohy; `false` ho vypne i s tabem (Majetek, Úkoly), `true`
     *        zapne i bez tabu (Odeslaná pošta).
     */
    public function __construct(
        public readonly string $table,
        public readonly string $title,
        public readonly string $titleNew,
        public readonly array $tabs,
        public ?array $docStates = null,
        public ?FormHeaderInfo $headerInfo = null,
        public array $liveSummary = [],
        public readonly ?string $createLabel = null,
        public readonly bool $closeOnCreate = false,
        public readonly ?bool $attachmentPreview = null,
    ) {}

    /**
     * Má formulář vedle polí ukazovat náhled přílohy záznamu (#202 U9)?
     * Výslovná volba formuláře, jinak podle tabu Přílohy — i toho, který
     * přibyl až mezi záložkami z modulů.
     */
    public function hasAttachmentPreview(): bool
    {
        if ($this->attachmentPreview !== null) {
            return $this->attachmentPreview;
        }
        foreach ($this->tabs as $tab) {
            if ($tab->type === 'attachments') {
                return true;
            }
        }
        return false;
    }

    public function withDocStates(array $docStatesInfo): static
    {
        $clone = clone $this;
        $clone->docStates = $docStatesInfo;
        return $clone;
    }

    public function withHeaderInfo(?FormHeaderInfo $headerInfo): static
    {
        $clone = clone $this;
        $clone->headerInfo = $headerInfo;
        return $clone;
    }

    /**
     * Tatáž definice s dalšími záložkami na konci (záložky z modulů,
     * #172 D17). Bez záložek vrací sebe.
     *
     * @param list<FormTab> $tabs
     */
    public function withAppendedTabs(array $tabs): self
    {
        if ($tabs === []) {
            return $this;
        }
        return new self(
            $this->table,
            $this->title,
            $this->titleNew,
            [...$this->tabs, ...$tabs],
            $this->docStates,
            $this->headerInfo,
            $this->liveSummary,
            $this->createLabel,
            $this->closeOnCreate,
            $this->attachmentPreview,
        );
    }

    public function toArray(): array
    {
        $result = [
            'table'       => $this->table,
            'title'       => $this->title,
            'title_new'   => $this->titleNew,
            'tabs'        => array_map(
                fn(FormTab $tab) => $tab->toArray(),
                $this->tabs,
            ),
            'header_info' => $this->headerInfo?->toArray(),
        ];

        if ($this->docStates !== null) {
            $result['doc_states'] = $this->docStates;
        }
        // Jen když neprázdné — výstup ostatních formulářů se nemění.
        if ($this->liveSummary !== []) {
            $result['live_summary'] = $this->liveSummary;
        }
        if ($this->createLabel !== null && $this->createLabel !== '') {
            $result['create_label'] = $this->createLabel;
        }
        if ($this->closeOnCreate) {
            $result['close_on_create'] = true;
        }
        // Jen `true` — formulář bez náhledu klíč nenese (#202 U9).
        if ($this->hasAttachmentPreview()) {
            $result['attachment_preview'] = true;
        }

        return $result;
    }
}
