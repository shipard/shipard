-- Syntetická zdrojová databáze pro testy převodníku (#185 task U11) — první
-- snímek. Žádná reálná data. Čte ji konektor druhu `testSystem`
-- (tests/Fixtures/modules/test/importConnector).
--
-- `{p}` je prefix kódů, který test nahradí náhodnou hodnotou, aby se kódy
-- nesrazily se záznamy zdroje dat. Soubor má tvar dumpu: test za něj
-- připojí značku konce.
--
-- Fiskální roky:    2022  měsíce neúplné (chybí červen) — rok nejde založit
--                   2023  standardní: otevření, 12 měsíců, uzavření
--                   2024  prodloužený do 30. 6. 2025 — 18 měsíců
-- Typ období (`fiscal_months.period_type`): 0 otevření, 1 běžný měsíc,
--                   2 uzavření — jako v cíli
-- Střediska:        {p}A  používané ve všech letech
--                   {p}B  používané od roku 2023
--                   {p}C  používané jen v roce 2022
--                   {p}D  nikdy nepoužité
-- Bankovní účty:    {p}X  používaný ve všech letech; bez měny, čísla i účtu
--                           v účetnictví — cíl ho založit odmítne
--                   {p}Y  používaný od roku 2023; měna, IBAN (vymyšlený,
--                           platný kontrolní součet) a účet 221{p}
--                   {p}Z  používaný jen v roce 2022; účet 799{p}, bez měny
-- Účty a deník:    501{p}  používaný v letech 2022 a 2023
--                   518{p}  používaný od roku 2023
--                   321{p}  používaný ve všech letech
--                   221{p}  používaný od roku 2023
--                   395{p}  jen v roce 2022, jednostranný zápis — MD a D
--                           zdroje se v tom roce nerovnají
--                   799{p}  nikdy nepoužitý
-- Vlastní firma:    osoba {p}O (příznak `is_owner`) se sídlem {p}O-1
--                   a provozovnou {p}O-2 a bankovním účtem {p}O-BA1;
--                   identifikátory jsou vymyšlené (IČO jen s platným
--                   kontrolním součtem)
-- Osoby (partneři na dokladech, `docs.partner`):
--                   {p}A     používaná od roku 2023; sídlo {p}A-1, účty
--                            {p}A-BA1 (tuzemský) a {p}A-BA2 (jen IBAN)
--                   {p}B     používaná od roku 2023; neplatné IČO, DIČ,
--                            PSČ i číslo účtu — partnerovi jen varování
--                   {p}C     používaná jen v roce 2022
--                   {p}D     nikdy nepoužitá
--                   {p}LONG  používaná v roce 2024, kód delší než 10 znaků
--                            — osobu nejde založit
-- Registrace DPH:   {p}-cz      měsíční plátce od roku 2020, bez konce
--                   {p}-cz-old  čtvrtletní, ukončená v roce 2019
-- Typy položek:     {p}S  služby, {p}A  účetní položky, {p}X  vlastní typ
-- Položky (na dokladech přes `doc_items`), všechny v jednotce {p}U:
--                   {p}I1  služba, používaná od roku 2023
--                   {p}I2  účetní položka s účtem 501{p}, od roku 2023
--                   {p}I3  vlastní typ, používaná v roce 2024
--                   {p}I4  účetní položka s účtem 518{p}, v roce 2024
--                   {p}I5  používaná jen v roce 2022
--                   {p}I6  nikdy nepoužitá; kód má stejný jako {p}I1
-- Číselné řady (na dokladech přes `docs.series`); druh dokladu zdroje
-- `FV` = faktura vydaná, `FP` = faktura přijatá, ostatní Nový Shipard nemá:
--                   {p}N1  faktury vydané, kód {p}fv — od roku 2022
--                   {p}N2  druhá řada faktur vydaných, kód v čísle 2 —
--                          používaná v roce 2024
--                   {p}N3  faktury přijaté, kód {p}fp — v roce 2023
--                   {p}N4  zrušená řada — jen v roce 2022
--                   {p}N5  příjemky (typ, který Nový Shipard nemá) —
--                          používaná v roce 2024, řadu nejde založit
--                   {p}N6  výdejky (typ, který Nový Shipard nemá) — nikdy
--                          nepoužitá
-- Místa (#185 D121, D123) — strom budova › podlaží › místnost; typ místa je
-- systémový kód druhu místa v cíli (`{p}b` budova, `{p}f` podlaží, `{p}r`
-- místnost), `ident` klíč položky mapy:
--                   {p}B    budova A
--                   {p}F1   1. podlaží budovy A
--                   {p}F2   2. podlaží budovy A
--                   {p}R9   místnost v 1. podlaží
--                   {p}R10  místnost v 1. podlaží (v přirozeném pořadí za R9)
--                   {p}R20  místnost ve 2. podlaží
--                   {p}X    zrušený sklad v budově A — v archivu zdroje
--                   {p}C    budova B
--                   {p}C1   přízemí budovy B
-- Doklady pro oblast záznamů (`rec_docs` s řádky `rec_doc_rows`, #185 D113)
-- — zvlášť od tabulky `docs`, která krmí statistiky použití map. Stav:
-- `done` hotový, `confirmed` potvrzený (konektor ho převést neumí),
-- `deleted` smazaný. `{yy}` je dvojčíslí roku, které cíl dosadí za `%y`
-- vzorce čísla: popisek bere z názvu fiskálního roku, a ten rokem nezačíná.
--                   {p}R0  faktura vydaná roku 2022 — před obdobím od 2023
--                   {p}R1  faktura vydaná s DPH, řada {p}N1, partner {p}A,
--                          vlastní účet {p}Y; číslo podle vzorce řady
--                   {p}R2  účetní doklad bez řady: 501{p} MD / 321{p} D
--                   {p}R3  faktura zrušené řady {p}N4 — řada se od roku
--                          2023 nepřevádí, doklad také ne
--                   {p}R4  potvrzená faktura — konektor ji blokuje
--                   {p}R5  faktura partnera {p}LONG, kterého nejde založit
--                   {p}R6  faktura přijatá se střediskem {p}B, řada {p}N3
--                   {p}R7  faktura řady {p}N2 s číslem mimo vzorec řady
--                   {p}R8  příjemka — typ, který Nový Shipard nemá
--                   {p}R9  smazaná faktura
DROP TABLE IF EXISTS `fiscal_years`;
CREATE TABLE `fiscal_years` (
    `id` int NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(40) NOT NULL,
    `short_name` varchar(20) NOT NULL,
    `date_begin` date NOT NULL,
    `date_end` date NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `fiscal_years` VALUES
    (1,'2022','Rok 2022','R22{p}','2022-01-01','2022-12-31'),
    (2,'2023','Rok 2023','R23{p}','2023-01-01','2023-12-31'),
    (3,'2024','Rok 2024','R24{p}','2024-01-01','2025-06-30');

DROP TABLE IF EXISTS `fiscal_months`;
CREATE TABLE `fiscal_months` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `year` int NOT NULL,
    `period_type` tinyint NOT NULL,
    `date_begin` date NOT NULL,
    `date_end` date NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_year` (`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `fiscal_months` VALUES
    (1,'{p}2022-O',1,0,'2022-01-01','2022-01-01'),
    (2,'{p}2022-01',1,1,'2022-01-01','2022-01-31'),
    (3,'{p}2022-02',1,1,'2022-02-01','2022-02-28'),
    (4,'{p}2022-03',1,1,'2022-03-01','2022-03-31'),
    (5,'{p}2022-04',1,1,'2022-04-01','2022-04-30'),
    (6,'{p}2022-05',1,1,'2022-05-01','2022-05-31'),
    (7,'{p}2022-07',1,1,'2022-07-01','2022-07-31'),
    (8,'{p}2022-08',1,1,'2022-08-01','2022-08-31'),
    (9,'{p}2022-09',1,1,'2022-09-01','2022-09-30'),
    (10,'{p}2022-10',1,1,'2022-10-01','2022-10-31'),
    (11,'{p}2022-11',1,1,'2022-11-01','2022-11-30'),
    (12,'{p}2022-12',1,1,'2022-12-01','2022-12-31'),
    (13,'{p}2022-C',1,2,'2022-12-31','2022-12-31'),
    (14,'{p}2023-O',2,0,'2023-01-01','2023-01-01'),
    (15,'{p}2023-01',2,1,'2023-01-01','2023-01-31'),
    (16,'{p}2023-02',2,1,'2023-02-01','2023-02-28'),
    (17,'{p}2023-03',2,1,'2023-03-01','2023-03-31'),
    (18,'{p}2023-04',2,1,'2023-04-01','2023-04-30'),
    (19,'{p}2023-05',2,1,'2023-05-01','2023-05-31'),
    (20,'{p}2023-06',2,1,'2023-06-01','2023-06-30'),
    (21,'{p}2023-07',2,1,'2023-07-01','2023-07-31'),
    (22,'{p}2023-08',2,1,'2023-08-01','2023-08-31'),
    (23,'{p}2023-09',2,1,'2023-09-01','2023-09-30'),
    (24,'{p}2023-10',2,1,'2023-10-01','2023-10-31'),
    (25,'{p}2023-11',2,1,'2023-11-01','2023-11-30'),
    (26,'{p}2023-12',2,1,'2023-12-01','2023-12-31'),
    (27,'{p}2023-C',2,2,'2023-12-31','2023-12-31'),
    (28,'{p}2024-O',3,0,'2024-01-01','2024-01-01'),
    (29,'{p}2024-01',3,1,'2024-01-01','2024-01-31'),
    (30,'{p}2024-02',3,1,'2024-02-01','2024-02-29'),
    (31,'{p}2024-03',3,1,'2024-03-01','2024-03-31'),
    (32,'{p}2024-04',3,1,'2024-04-01','2024-04-30'),
    (33,'{p}2024-05',3,1,'2024-05-01','2024-05-31'),
    (34,'{p}2024-06',3,1,'2024-06-01','2024-06-30'),
    (35,'{p}2024-07',3,1,'2024-07-01','2024-07-31'),
    (36,'{p}2024-08',3,1,'2024-08-01','2024-08-31'),
    (37,'{p}2024-09',3,1,'2024-09-01','2024-09-30'),
    (38,'{p}2024-10',3,1,'2024-10-01','2024-10-31'),
    (39,'{p}2024-11',3,1,'2024-11-01','2024-11-30'),
    (40,'{p}2024-12',3,1,'2024-12-01','2024-12-31'),
    (41,'{p}2025-01',3,1,'2025-01-01','2025-01-31'),
    (42,'{p}2025-02',3,1,'2025-02-01','2025-02-28'),
    (43,'{p}2025-03',3,1,'2025-03-01','2025-03-31'),
    (44,'{p}2025-04',3,1,'2025-04-01','2025-04-30'),
    (45,'{p}2025-05',3,1,'2025-05-01','2025-05-31'),
    (46,'{p}2025-06',3,1,'2025-06-01','2025-06-30'),
    (47,'{p}2024-C',3,2,'2025-06-30','2025-06-30');

DROP TABLE IF EXISTS `cost_centers`;
CREATE TABLE `cost_centers` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(80) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `cost_centers` VALUES
    (1,'{p}A','Vývoj'),
    (2,'{p}B','Obchod'),
    (3,'{p}C','Zrušená pobočka'),
    (4,'{p}D','Nikdy nepoužité');

DROP TABLE IF EXISTS `bank_accounts`;
CREATE TABLE `bank_accounts` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(80) NOT NULL,
    `currency` varchar(3) NULL,
    `iban` varchar(34) NULL,
    `account` varchar(20) NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `bank_accounts` VALUES
    (1,'{p}X','Hlavní účet',NULL,NULL,NULL),
    (2,'{p}Y','Spořicí účet','czk','CZ6508000000192000145399','221{p}'),
    (3,'{p}Z','Zrušený účet',NULL,NULL,'799{p}');

DROP TABLE IF EXISTS `docs`;
CREATE TABLE `docs` (
    `id` int NOT NULL,
    `doc_date` date NOT NULL,
    `cost_center` int NULL,
    `bank_account` int NULL,
    `amount` decimal(12,2) NOT NULL DEFAULT 0,
    `partner` int NULL,
    `series` int NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `docs` VALUES
    (1,'2022-03-10',1,1,1000.00,4,1),
    (2,'2022-06-20',3,3,200.00,4,4),
    (3,'2022-11-05',3,1,300.50,NULL,4),
    (4,'2023-02-14',1,1,1500.00,2,1),
    (5,'2023-05-02',2,2,250.00,3,3),
    (6,'2023-09-30',2,1,750.00,2,1),
    (7,'2024-01-15',1,2,4000.00,6,5),
    (8,'2024-04-01',2,1,125.25,2,2);

DROP TABLE IF EXISTS `number_series`;
CREATE TABLE `number_series` (
    `id` int NOT NULL,
    `ident` varchar(20) NOT NULL,
    `code` varchar(30) NOT NULL,
    `name` varchar(80) NOT NULL,
    `doc_kind` varchar(10) NOT NULL,
    `number_code` varchar(10) NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `number_series` VALUES
    (1,'{p}N1','{p}fv','Faktury vydané','FV',NULL),
    (2,'{p}N2','{p}fv-2','Faktury vydané zahraničí','FV','2'),
    (3,'{p}N3','{p}fp','Faktury přijaté','FP',NULL),
    (4,'{p}N4','{p}old','Zrušená řada','FV','9'),
    (5,'{p}N5','{p}wh','Skladové příjemky','PRIJ',NULL),
    (6,'{p}N6','{p}wh-old','Staré výdejky','VYD',NULL);

DROP TABLE IF EXISTS `accounts`;
CREATE TABLE `accounts` (
    `id` int NOT NULL,
    `number` varchar(12) NOT NULL,
    `name` varchar(80) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `accounts` VALUES
    (1,'501{p}','Spotřeba materiálu'),
    (2,'518{p}','Ostatní služby'),
    (3,'321{p}','Dodavatelé'),
    (4,'221{p}','Bankovní účet'),
    (5,'395{p}','Vnitřní zúčtování'),
    (6,'799{p}','Nikdy nepoužitý');

DROP TABLE IF EXISTS `journal`;
CREATE TABLE `journal` (
    `id` int NOT NULL,
    `doc_date` date NOT NULL,
    `account` int NOT NULL,
    `debit` decimal(12,2) NOT NULL DEFAULT 0,
    `credit` decimal(12,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_date` (`doc_date`),
    KEY `idx_account` (`account`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `journal` VALUES
    (1,'2022-03-10',1,1000.00,0.00),
    (2,'2022-03-10',3,0.00,1000.00),
    (3,'2022-06-20',5,200.00,0.00),
    (4,'2023-02-14',2,1500.00,0.00),
    (5,'2023-02-14',3,0.00,1500.00),
    (6,'2023-05-02',3,250.00,0.00),
    (7,'2023-05-02',4,0.00,250.00),
    (8,'2023-09-30',1,750.00,0.00),
    (9,'2023-09-30',3,0.00,750.00),
    (10,'2024-01-15',2,4000.00,0.00),
    (11,'2024-01-15',3,0.00,4000.00),
    (12,'2024-04-01',3,125.25,0.00),
    (13,'2024-04-01',4,0.00,125.25);

DROP TABLE IF EXISTS `persons`;
CREATE TABLE `persons` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(80) NOT NULL,
    `company_id` varchar(20) NULL,
    `vat_id` varchar(20) NULL,
    `is_owner` tinyint NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `persons` VALUES
    (1,'{p}O','Zkušební firma {p} s.r.o.','52654150','CZ52654150',1),
    (2,'{p}A','Odběratel {p} s.r.o.','90704118','CZ90704118',0),
    (3,'{p}B','Dodavatel {p}','12345678','CZ12345678',0),
    (4,'{p}C','Dřívější partner {p}',NULL,NULL,0),
    (5,'{p}D','Nepoužitý partner {p}',NULL,NULL,0),
    (6,'{p}LONG','Partner {p} s dlouhým kódem',NULL,NULL,0);

DROP TABLE IF EXISTS `person_addresses`;
CREATE TABLE `person_addresses` (
    `id` int NOT NULL,
    `person` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `address_type` tinyint NOT NULL,
    `street` varchar(80) NOT NULL,
    `city` varchar(80) NOT NULL,
    `zip` varchar(10) NOT NULL,
    `country` varchar(2) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_person` (`person`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `person_addresses` VALUES
    (1,1,'{p}O-1',1,'Dlouhá 12','Zlín','76001','cz'),
    (2,1,'{p}O-2',3,'Krátká 3','Brno','60200','cz'),
    (3,2,'{p}A-1',1,'Hlavní 1','Praha','11000','cz'),
    (4,3,'{p}B-1',1,'Vedlejší 2','Brno','6020','cz');

DROP TABLE IF EXISTS `person_bank_accounts`;
CREATE TABLE `person_bank_accounts` (
    `id` int NOT NULL,
    `person` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `account_number` varchar(50) NOT NULL DEFAULT '',
    `iban` varchar(34) NULL,
    `order_pos` smallint NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_person` (`person`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `person_bank_accounts` VALUES
    (1,1,'{p}O-BA1','19-2000145399/0800','CZ6508000000192000145399',1),
    (2,2,'{p}A-BA1','2000145399/0800',NULL,1),
    (3,2,'{p}A-BA2','','DE89370400440532013000',2),
    (4,3,'{p}B-BA1','123456/0100',NULL,1);

DROP TABLE IF EXISTS `vat_registrations`;
CREATE TABLE `vat_registrations` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(50) NOT NULL,
    `country` varchar(2) NOT NULL,
    `vat_id` varchar(20) NULL,
    `tax_office` int NULL,
    `period_kind` tinyint NOT NULL,
    `valid_from` date NULL,
    `valid_to` date NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `vat_registrations` VALUES
    (1,'{p}-cz','DPH CZ','cz','CZ52654150',NULL,1,'2020-01-01',NULL),
    (2,'{p}-cz-old','DPH CZ do 2019','cz','CZ52654150',NULL,2,'2015-01-01','2019-12-31');

DROP TABLE IF EXISTS `item_types`;
CREATE TABLE `item_types` (
    `id` int NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(50) NOT NULL,
    `item_type` tinyint NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `item_types` VALUES
    (1,'{p}S','Služby',0),
    (2,'{p}A','Účetní položky',2),
    (3,'{p}X','Vlastní typ',3);

DROP TABLE IF EXISTS `items`;
CREATE TABLE `items` (
    `id` int NOT NULL,
    `ident` varchar(20) NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(80) NOT NULL,
    `type` int NOT NULL,
    `unit` varchar(20) NOT NULL,
    `account` int NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `items` VALUES
    (1,'{p}I1','{p}I1','Konzultace',1,'{p}U',NULL),
    (2,'{p}I2','{p}I2','Spotřeba materiálu',2,'{p}U',1),
    (3,'{p}I3','{p}I3','Poštovné',3,'{p}U',NULL),
    (4,'{p}I4','{p}I4','Ostatní služby',2,'{p}U',2),
    (5,'{p}I5','{p}I5','Stará položka',1,'{p}U',NULL),
    (6,'{p}I6','{p}I1','Konzultace podruhé',1,'{p}U',NULL);

DROP TABLE IF EXISTS `doc_items`;
CREATE TABLE `doc_items` (
    `id` int NOT NULL,
    `doc` int NOT NULL,
    `item` int NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `doc_items` VALUES
    (1,4,1),
    (2,6,1),
    (3,5,2),
    (4,7,3),
    (5,8,4),
    (6,1,5),
    (7,2,5);

DROP TABLE IF EXISTS `places`;
CREATE TABLE `places` (
    `id` int NOT NULL,
    `ident` varchar(20) NOT NULL,
    `code` varchar(20) NOT NULL,
    `name` varchar(80) NOT NULL,
    `type` varchar(16) NOT NULL,
    `parent` int NULL,
    `archived` tinyint NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `places` VALUES
    (1,'{p}B','{p}B','Budova A','{p}b',NULL,0),
    (2,'{p}F1','{p}F1','1. podlaží','{p}f',1,0),
    (3,'{p}F2','{p}F2','2. podlaží','{p}f',1,0),
    (4,'{p}R10','{p}R10','Místnost 10','{p}r',2,0),
    (5,'{p}R9','{p}R9','Místnost 9','{p}r',2,0),
    (6,'{p}R20','{p}R20','Místnost 20','{p}r',3,0),
    (7,'{p}X','{p}X','Zrušený sklad','{p}r',1,1),
    (8,'{p}C','{p}C','Budova B','{p}b',NULL,0),
    (9,'{p}C1','{p}C1','Přízemí','{p}f',8,0);

DROP TABLE IF EXISTS `rec_docs`;
CREATE TABLE `rec_docs` (
    `id` int NOT NULL,
    `ident` varchar(20) NOT NULL,
    `doc_number` varchar(20) NOT NULL,
    `doc_kind` varchar(10) NOT NULL,
    `state` varchar(10) NOT NULL,
    `series` int NULL,
    `acc_date` date NOT NULL,
    `partner` int NULL,
    `cost_center` int NULL,
    `bank_account` int NULL,
    `with_vat` tinyint NOT NULL DEFAULT 0,
    `title` varchar(80) NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_date` (`acc_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `rec_docs` VALUES
    (1,'{p}R1','1{yy}0001','FV','done',1,'2023-02-14',2,NULL,2,1,'Konzultace únor'),
    (2,'{p}R2','UD-23-1','UD','done',NULL,'2023-07-31',NULL,NULL,NULL,0,'Přeúčtování materiálu'),
    (3,'{p}R3','9230007','FV','done',4,'2023-03-01',2,NULL,NULL,0,'Doklad zrušené řady'),
    (4,'{p}R4','1{yy}0002','FV','confirmed',1,'2023-04-10',2,NULL,NULL,0,'Potvrzený doklad'),
    (5,'{p}R5','1{yy}0003','FV','done',1,'2024-02-01',6,NULL,2,0,'Doklad partnera, kterého nejde založit'),
    (6,'{p}R6','2{yy}0001','FP','done',3,'2023-06-15',3,2,NULL,0,'Nákup materiálu'),
    (7,'{p}R7','F-2024/17','FV','done',2,'2024-04-01',2,1,2,0,'Faktura s číslem mimo vzorec'),
    (8,'{p}R8','P-1','PRIJ','done',5,'2024-01-15',3,NULL,NULL,0,'Příjemka'),
    (9,'{p}R9','1{yy}0004','FV','deleted',1,'2023-08-08',2,NULL,NULL,0,'Smazaný doklad'),
    (10,'{p}R0','1220001','FV','done',1,'2022-05-05',4,NULL,NULL,0,'Doklad před převáděným obdobím');

DROP TABLE IF EXISTS `rec_doc_rows`;
CREATE TABLE `rec_doc_rows` (
    `id` int NOT NULL,
    `doc` int NOT NULL,
    `item` int NULL,
    `account` int NULL,
    `side` char(1) NULL,
    `text` varchar(80) NOT NULL,
    `quantity` decimal(12,3) NOT NULL DEFAULT 1,
    `unit_price` decimal(12,2) NOT NULL DEFAULT 0,
    `vat_code` varchar(10) NULL,
    PRIMARY KEY (`id`),
    KEY `idx_doc` (`doc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `rec_doc_rows` VALUES
    (1,1,1,NULL,NULL,'Konzultace únor',2.000,500.00,'cz-120'),
    (2,2,NULL,1,'D','Spotřeba materiálu',1.000,500.00,NULL),
    (3,2,NULL,3,'C','Dodavatelé',1.000,500.00,NULL),
    (4,3,1,NULL,NULL,'Konzultace',1.000,100.00,NULL),
    (5,4,1,NULL,NULL,'Konzultace',1.000,100.00,NULL),
    (6,5,1,NULL,NULL,'Konzultace',1.000,100.00,NULL),
    (7,6,2,NULL,NULL,'Materiál',3.000,250.00,NULL),
    (8,7,4,NULL,NULL,'Ostatní služby',1.000,125.25,NULL),
    (9,8,3,NULL,NULL,'Poštovné',1.000,50.00,NULL),
    (10,9,1,NULL,NULL,'Konzultace',1.000,100.00,NULL),
    (11,10,5,NULL,NULL,'Stará položka',1.000,100.00,NULL);
