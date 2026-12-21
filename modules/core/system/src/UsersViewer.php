<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System;

use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\TableViewer;

/**
 * Uživatelé (core_system_users) — settings viewer, admin only (systémovou
 * tabulku hlídá TableAccessGuard). `password_hash` je sensitive: nikdy se
 * nečte hodnota, jen indikátor `IS NOT NULL`.
 *
 * Přehled ukazuje **způsoby přihlášení** uživatele (#44 D4): heslo jako
 * příznak a připojené účty poskytovatelů ze služby `UserIdentities`.
 * Tab **Pozvánky** (#220 D4) je historie pozvánek uživatele bez odkazu —
 * kdy, kdo, kanál, doručení, platnost a odvozený stav.
 *
 * Viewer vlastní akce detailu nemá: Poslat pozvánku, Vytvořit odkaz
 * pozvánky, Zrušit pozvánku a Odpojit účet jsou akce záznamu modulu
 * (`Actions\`, deklarace `recordActions`).
 */
class UsersViewer extends TableViewer
{
    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT `id`, `login`, `full_name`, `email`, `is_active`, `is_admin`,'
            . ' `is_system`, (`password_hash` IS NOT NULL) AS `has_password`'
            . ' FROM `' . $this->table . '`';

        $conditions = [];
        $params = [];

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(
                ['login', 'full_name', 'email'],
                $search,
            );
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY `is_active` DESC, `login` ASC, `id` ASC';

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    public function renderRow(array $rowData): array
    {
        $badges = [];
        if (!empty($rowData['is_admin'])) {
            $badges[] = ['text' => $this->sharedText('statusAdmin', 'admin'), 'class' => 'info'];
        }
        if (!empty($rowData['is_system'])) {
            $badges[] = ['text' => $this->sharedText('statusSystem', 'system'), 'class' => 'muted'];
        }
        if (empty($rowData['is_active'])) {
            $badges[] = ['text' => $this->sharedText('statusInactive', 'inactive'), 'class' => 'muted'];
        }
        if (empty($rowData['has_password']) && empty($rowData['is_system'])) {
            $badges[] = ['text' => $this->text('noPassword', 'no password'), 'class' => 'warning'];
        }

        return [
            'id' => (int) $rowData['id'],
            't1' => (string) ($rowData['full_name'] ?? ''),
            't2' => [
                'text'  => ($rowData['login'] ?? '')
                    . (!empty($rowData['email']) ? ' · ' . $rowData['email'] : ''),
                'class' => 'muted',
            ],
            'i1' => $badges,
        ];
    }

    /**
     * Záznam pro detail: jen bezpečné sloupce (heslo jako příznak
     * `has_password`); Osoba — sloupec přidává rozšíření z base.persons
     * (#93 D6), zdroj dat bez Osob ho nemá.
     */
    protected function loadDetailRecord(int $recordId): ?array
    {
        $hasPerson = $this->hasColumn('person');
        return $this->db->fetchRow(
            'SELECT `id`, `login`, `full_name`, `email`, `is_active`, `is_admin`,'
            . ' `is_system`, (`password_hash` IS NOT NULL) AS `has_password`'
            . ($hasPerson ? ', `person`' : '')
            . ' FROM `' . $this->table . '` WHERE `id` = %i',
            $recordId,
        );
    }

    /**
     * Titulek jméno, podtitul login; bez jména je titulkem login (#140 §2) —
     * vzor tabulky `{full_name} ({login})` by dal „(login)“. Login je tak
     * v hlavičce vždy a Přehled ho neopakuje.
     */
    protected function detailHeader(array $record): DetailHeader
    {
        $fullName = trim((string) ($record['full_name'] ?? ''));
        $login = trim((string) ($record['login'] ?? ''));
        if ($fullName !== '') {
            return new DetailHeader($fullName, $login !== '' ? $login : null);
        }
        return new DetailHeader($login !== '' ? $login : '#' . (int) ($record['id'] ?? 0));
    }

    protected function detailTabs(array $record): array
    {
        $identity = [
            ['label' => $this->columnLabel('email', 'E-mail'), 'value' => (string) ($record['email'] ?? '')],
        ];
        if (array_key_exists('person', $record)) {
            $identity[] = [
                'label' => $this->sharedText('person', 'Person'),
                'value' => $this->personName($record['person'] ?? null),
            ];
        }

        $account = [
            ['label' => $this->columnLabel('is_active', 'Active'), 'value' => $this->yesNoText(!empty($record['is_active']))],
            ['label' => $this->columnLabel('is_admin', 'Administrator'), 'value' => $this->yesNoText(!empty($record['is_admin']))],
        ];

        return [
            [
                'id'      => 'overview',
                'label'   => $this->defaultOverviewLabel(),
                'content' => [
                    'type'   => 'properties',
                    'groups' => [
                        ['title' => $this->sharedText('groupIdentity', 'Identity'), 'items' => $identity],
                        ['title' => $this->text('groupAccount', 'Account'), 'items' => $account],
                        ['title' => $this->text('groupSignIn', 'Sign-in'), 'items' => $this->signInItems($record)],
                    ],
                ],
            ],
            [
                'id'      => 'invitations',
                'label'   => $this->detailTabLabel('core.system.viewerDetailLabels', 'invitations', 'Invitations'),
                'content' => $this->invitationsContent((int) ($record['id'] ?? 0)),
            ],
        ];
    }

    /**
     * Historie pozvánek uživatele (#220 D4), nejnovější nahoře: evidence
     * tokenů účelu pozvánky bez hashe a bez odkazu. Tab má i neaktivní
     * uživatel — je to historie. Řádky z doby před evidencí nemají kanál,
     * doručení ani způsob přijetí a ukazují „—“.
     *
     * @return array<string, mixed> blok `table`, bez pozvánek blok `empty`
     */
    private function invitationsContent(int $userId): array
    {
        $history = (new AuthTokenService($this->db))->history($userId, AuthTokenService::PURPOSE_INVITE);
        if ($history === []) {
            return [
                'type' => 'empty',
                'text' => $this->text('invitations.empty', 'The user has not been sent any invitation yet.'),
            ];
        }

        $now = time();
        $rows = [];
        foreach ($history as $invitation) {
            $createdBy = trim((string) ($invitation['created_by_name'] ?? ''));
            $rows[] = [
                'created'   => $this->formatDateTime($invitation['created'] ?? null),
                'createdBy' => $createdBy !== '' ? $createdBy : null,
                'channel'   => $this->invitationChannel($invitation),
                'delivery'  => $this->invitationDelivery($invitation),
                'expires'   => $this->formatDateTime($invitation['expires'] ?? null),
                'state'     => $this->invitationState($invitation, $now),
            ];
        }

        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'created', 'label' => $this->text('invitations.created', 'Created')],
                ['id' => 'createdBy', 'label' => $this->text('invitations.createdBy', 'Created by')],
                ['id' => 'channel', 'label' => $this->text('invitations.channel', 'Channel')],
                ['id' => 'delivery', 'label' => $this->text('invitations.delivery', 'Delivery')],
                ['id' => 'expires', 'label' => $this->text('invitations.expires', 'Valid until')],
                ['id' => 'state', 'label' => $this->sharedText('state', 'State')],
            ],
            'rows'    => $rows,
        ];
    }

    /** @param array<string, mixed> $invitation */
    private function invitationChannel(array $invitation): ?string
    {
        return match ($invitation['channel'] ?? null) {
            AuthTokenService::CHANNEL_EMAIL => $this->text('invitations.channel.email', 'E-mail'),
            AuthTokenService::CHANNEL_LINK  => $this->text('invitations.channel.link', 'Link'),
            default                         => null,
        };
    }

    /**
     * Doručení pozvánky e-mailem, jak ho zapsala fronta pošty; odkaz se
     * nedoručuje.
     *
     * @param array<string, mixed> $invitation
     */
    private function invitationDelivery(array $invitation): ?string
    {
        if (($invitation['channel'] ?? null) !== AuthTokenService::CHANNEL_EMAIL) {
            return null;
        }

        return match ($invitation['delivery'] ?? null) {
            AuthTokenService::DELIVERY_SENT       => $this->text('invitations.delivery.sent', 'Sent'),
            AuthTokenService::DELIVERY_REDIRECTED => $this->text('invitations.delivery.redirected', 'Redirected'),
            AuthTokenService::DELIVERY_DROPPED    => $this->text('invitations.delivery.dropped', 'Held back by the mail safety'),
            AuthTokenService::DELIVERY_QUEUED     => $this->text('invitations.delivery.queued', 'In the queue'),
            AuthTokenService::DELIVERY_FAILED     => $this->text('invitations.delivery.failed', 'Failed'),
            default                               => null,
        };
    }

    /**
     * Stav pozvánky se neukládá, odvozuje se: přijatá (podle způsobu) →
     * zrušená (podle důvodu) → prošlá → čeká.
     *
     * @param array<string, mixed> $invitation
     */
    private function invitationState(array $invitation, int $now): string
    {
        if (($invitation['used_at'] ?? null) !== null) {
            return match ($invitation['used_via'] ?? null) {
                AuthTokenService::VIA_PASSWORD => $this->text('invitations.state.acceptedPassword', 'Accepted — with a password'),
                AuthTokenService::VIA_IDENTITY => $this->text('invitations.state.acceptedIdentity', 'Accepted — with a provider account'),
                default                        => $this->text('invitations.state.accepted', 'Accepted'),
            };
        }
        if (($invitation['revoked_at'] ?? null) !== null) {
            return ($invitation['revoke_reason'] ?? null) === AuthTokenService::REASON_REPLACED
                ? $this->text('invitations.state.replaced', 'Replaced')
                : $this->text('invitations.state.revoked', 'Revoked');
        }

        $expires = strtotime((string) ($invitation['expires'] ?? ''));
        return $expires !== false && $expires < $now
            ? $this->text('invitations.state.expired', 'Expired')
            : $this->text('invitations.state.pending', 'Pending');
    }

    /**
     * Způsoby přihlášení uživatele: heslo (jen příznak) a za každý
     * připojený účet poskytovatele položka s jeho názvem z politiky
     * přihlášení. Poskytovatel, který v politice už není, se pozná podle id
     * a poznámky — účet zůstává připojený, jen se jím teď přihlásit nejde.
     *
     * @return list<array{label: string, value: string}>
     */
    private function signInItems(array $record): array
    {
        $items = [[
            'label' => $this->text('signInPassword', 'Password'),
            'value' => !empty($record['has_password'])
                ? $this->text('valueSet', 'set')
                : $this->text('valueNotSet', 'not set'),
        ]];

        foreach ((new UserIdentities($this->db))->listForUser((int) ($record['id'] ?? 0)) as $identity) {
            $providerId = (string) ($identity['provider'] ?? '');
            $label = SignInProviders::label($this->dsConfig, $providerId);

            $parts = [];
            $email = trim((string) ($identity['email_at_link'] ?? ''));
            if ($email !== '') {
                $parts[] = $email;
            }
            $linked = $this->formatDate($identity['created'] ?? null);
            if ($linked !== null) {
                $parts[] = $this->text('identityLinked', 'linked {date}', ['date' => $linked]);
            }
            $lastLogin = $this->formatDateTime($identity['last_login'] ?? null);
            $parts[] = $lastLogin !== null
                ? $this->text('identityLastLogin', 'last sign-in {date}', ['date' => $lastLogin])
                : $this->text('identityNeverUsed', 'no sign-in yet');

            $items[] = [
                'label' => $label ?? ($this->dsConfig === null
                    ? $providerId
                    : $this->text('identityProviderUnknown', '{provider} (not in sign-in settings)', ['provider' => $providerId])),
                'value' => implode(' · ', $parts),
            ];
        }

        return $items;
    }

    /**
     * Text vieweru z katalogu `core.system.viewerDetailLabels` (sekce `texts`).
     *
     * @param array<string, scalar> $params
     */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText('core.system.viewerDetailLabels', $key, $englishFallback, $params);
    }

    /** Jméno navázané Osoby; prázdné bez vazby i u vazby na neexistující Osobu. */
    private function personName(mixed $personId): string
    {
        if ($personId === null || (int) $personId <= 0) {
            return '';
        }
        $row = $this->db->fetchRow(
            'SELECT `full_name` FROM `base_persons_persons` WHERE `id` = %i',
            (int) $personId,
        );
        return $row !== null ? (string) ($row['full_name'] ?? '') : '';
    }
}
