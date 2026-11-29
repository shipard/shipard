-- Syntetická zdrojová databáze pro testy převodníku (#185 task U11) — druhý
-- snímek: středisko {p}D zmizelo, přibylo {p}E a jeden doklad. Žádná reálná data. Čte ji konektor druhu `testSystem`
-- (tests/Fixtures/modules/test/importConnector).
--
-- `{p}` je prefix kódů, který test nahradí náhodnou hodnotou, aby se kódy
-- nesrazily se záznamy zdroje dat. Soubor má tvar dumpu: test za něj
-- připojí značku konce.
--
-- Střediska:        {p}A  používané ve všech letech
--                   {p}B  používané od roku 2023
--                   {p}C  používané jen v roce 2022
--                   {p}E  nové, používané v roce 2024
-- Bankovní účty:    {p}X  používaný ve všech letech
--                   {p}Y  používaný od roku 2023
--                   {p}Z  používaný jen v roce 2022
DROP TABLE IF EXISTS `fiscal_years`;
CREATE TABLE `fiscal_years` (
    `id` int NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(40) NOT NULL,
    `date_begin` date NOT NULL,
    `date_end` date NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `fiscal_years` VALUES
    (1,'2022','Rok 2022','2022-01-01','2022-12-31'),
    (2,'2023','Rok 2023','2023-01-01','2023-12-31'),
    (3,'2024','Rok 2024','2024-01-01','2024-12-31');

DROP TABLE IF EXISTS `cost_centers`;
CREATE TABLE `cost_centers` (
    `id` int NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(80) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `cost_centers` VALUES
    (1,'{p}A','Vývoj'),
    (2,'{p}B','Obchod'),
    (3,'{p}C','Zrušená pobočka'),
    (5,'{p}E','Nová pobočka');

DROP TABLE IF EXISTS `bank_accounts`;
CREATE TABLE `bank_accounts` (
    `id` int NOT NULL,
    `code` varchar(10) NOT NULL,
    `name` varchar(80) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `bank_accounts` VALUES
    (1,'{p}X','Hlavní účet'),
    (2,'{p}Y','Spořicí účet'),
    (3,'{p}Z','Zrušený účet');

DROP TABLE IF EXISTS `docs`;
CREATE TABLE `docs` (
    `id` int NOT NULL,
    `doc_date` date NOT NULL,
    `cost_center` int NULL,
    `bank_account` int NULL,
    `amount` decimal(12,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `docs` VALUES
    (1,'2022-03-10',1,1,1000.00),
    (2,'2022-06-20',3,3,200.00),
    (3,'2022-11-05',3,1,300.50),
    (4,'2023-02-14',1,1,1500.00),
    (5,'2023-05-02',2,2,250.00),
    (6,'2023-09-30',2,1,750.00),
    (7,'2024-01-15',1,2,4000.00),
    (8,'2024-04-01',2,1,125.25),
    (9,'2024-06-10',5,1,990.00);
