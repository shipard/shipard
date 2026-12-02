<?php

declare(strict_types=1);

namespace Shipard\Core\Markdown;

/**
 * Kam jde HTML z Markdownu (#192 D6) — profil říká, co cíl unese.
 *
 *  - `Print`: stránka tisku. Papír odkaz neotevře — vypíše se text
 *    s adresou v závorce.
 *  - `Email`: HTML část zprávy. Odkaz je `<a href>`, ale jen na `http(s)`
 *    a `mailto`.
 *
 * Profil pro obrazovku neexistuje: detail kreslí frontend stejným parserem
 * jako editor (D9). Přibude s prvním konzumentem na serveru.
 */
enum MarkdownProfile: string
{
    case Print = 'print';
    case Email = 'email';
}
