-- Syntetická zdrojová databáze pro testy surové vrstvy (#185). Žádná reálná
-- data. Nese všechno, co má balič a načtení zvládnout: tabulku InnoDB
-- s diakritikou a binárními daty, tabulku mimo InnoDB s nulovými daty,
-- tabulku s vymyšlenými „tajemstvími“ (D39), tabulky vynechané profilem
-- a pohled (do dumpu nepatří).
SET SESSION sql_mode = '';

CREATE TABLE `items` (
    `id` int NOT NULL AUTO_INCREMENT,
    `name` varchar(80) NOT NULL,
    `price` decimal(12,2) NOT NULL DEFAULT 0,
    `data` blob NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

INSERT INTO `items` (`id`, `name`, `price`, `data`) VALUES
    (1, 'Žluťoučký kůň', 100.50, UNHEX('00FF10277F')),
    (2, 'Řádek s ''apostrofem'' a ; středníkem', 0.00, NULL),
    (3, 'Third item', 9999999.99, UNHEX(''));

CREATE TABLE `legacy_notes` (
    `id` int NOT NULL,
    `created` date NOT NULL DEFAULT '0000-00-00',
    `changed` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
    `note` text NULL,
    PRIMARY KEY (`id`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

INSERT INTO `legacy_notes` (`id`, `created`, `changed`, `note`) VALUES
    (1, '0000-00-00', '0000-00-00 00:00:00', 'zero dates'),
    (2, '2020-05-01', '2020-05-01 12:00:00', 'ordinary dates');

-- Vymyšlená „tajemství“ pro vymazání sloupců (D39): sloupec s NULL, sloupec
-- NOT NULL, blob, binární sloupec pevné délky a podezřelý sloupec, který
-- profil nejmenuje (`web_secret`). `login_attempts` je netextový.
CREATE TABLE `bank_accounts` (
    `id` int NOT NULL AUTO_INCREMENT,
    `name` varchar(80) NOT NULL,
    `api_token` varchar(120) NULL,
    `cert_password` varchar(60) NOT NULL DEFAULT '',
    `key_blob` blob NULL,
    `pin_code` binary(4) NOT NULL,
    `login_attempts` int NOT NULL DEFAULT 0,
    `web_secret` varchar(40) NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

INSERT INTO `bank_accounts` (`id`, `name`, `api_token`, `cert_password`, `key_blob`, `pin_code`, `login_attempts`, `web_secret`) VALUES
    (1, 'Běžný účet', 'tok-FAKE-1111', 'cert-FAKE-pass', UNHEX('DEADBEEF'), '1234', 3, 'web-FAKE-secret'),
    (2, 'Spořicí účet', NULL, '', NULL, UNHEX('00000000'), 0, NULL),
    (3, 'Účet s prázdnými hodnotami', '', 'cert-FAKE-2', UNHEX(''), '9999', 1, '');

CREATE TABLE `events_log` (
    `id` int NOT NULL AUTO_INCREMENT,
    `message` varchar(200) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `events_log` (`message`) VALUES ('left out by the profile pattern');

CREATE TABLE `cache_data` (
    `id` int NOT NULL,
    `payload` text NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `cache_data` (`id`, `payload`) VALUES (1, 'left out by exact name');

CREATE VIEW `v_items` AS SELECT `id`, `name` FROM `items`;
