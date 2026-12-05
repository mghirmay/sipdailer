-- A small stand-in for MagnusBilling 7's `mbilling` database: only the tables/columns the migration reads,
-- with made-up customers. Column names follow MagnusBilling 7.x; run tools/inspect-mbilling.sh on the server
-- to compare with the real schema before the first real migration.

DROP TABLE IF EXISTS pkg_group_user, pkg_user, pkg_sip, pkg_trunk, pkg_prefix, pkg_rate, pkg_cdr, pkg_refill;

CREATE TABLE pkg_group_user (id INT PRIMARY KEY, name VARCHAR(60), id_user_type INT);
INSERT INTO pkg_group_user VALUES (1, 'Administrator', 1), (3, 'Client', 3);

CREATE TABLE pkg_user (
  id INT PRIMARY KEY AUTO_INCREMENT, id_user INT DEFAULT 1, id_group INT, id_plan INT,
  username VARCHAR(20), password VARCHAR(100), credit DECIMAL(15,5), active TINYINT DEFAULT 1,
  creationdate TIMESTAMP DEFAULT CURRENT_TIMESTAMP, firstname VARCHAR(50), lastname VARCHAR(50),
  email VARCHAR(100), typepaid TINYINT DEFAULT 0
);
INSERT INTO pkg_user (id, id_group, id_plan, username, password, credit, active, creationdate, firstname, lastname, email) VALUES
 (1, 1, 1, 'root',        '74913f5cd5f61ec0bcfdb775414c2fb3d161b620', 0.00000, 1, '2023-01-01 10:00:00', 'Admin', '', 'admin@example.org'),
 (2, 3, 1, '4917000001',  'plainpw1',                          12.34567, 1, '2023-02-01 10:00:00', 'Abel', 'Test', 'abel@example.org'),
 (3, 3, 1, '4917000002',  '5f4dcc3b5aa765d61d8327deb882cf99',  0.10000, 1, '2023-03-01 10:00:00', 'Bea', 'Test', 'bea@example.org'),
 (4, 3, 1, '4917000003',  'oldpw',                             49.00000, 0, '2023-04-01 10:00:00', 'Cy', 'Inactive', '');

CREATE TABLE pkg_sip (
  id INT PRIMARY KEY AUTO_INCREMENT, id_user INT, name VARCHAR(80), accountcode VARCHAR(30), secret VARCHAR(80),
  callerid VARCHAR(80), context VARCHAR(80) DEFAULT 'billing', host VARCHAR(31) DEFAULT 'dynamic',
  nat VARCHAR(40) DEFAULT 'force_rport,comedia', allow VARCHAR(100), lineStatus VARCHAR(50)
);
INSERT INTO pkg_sip (id, id_user, name, accountcode, secret, callerid, allow) VALUES
 (11, 2, '4917000001', '4917000001', 'sipsecret1', '4917000001', 'gsm,alaw,ulaw'),
 (12, 3, '4917000002', '4917000002', 'sipsecret2', 'Bea',        'g711,g729'),
 (13, 4, '4917000003', '4917000003', 'sipsecret3', '',           'all'),
 (14, 99, 'orphan',    'orphan',     'x',          '',           'gsm');

CREATE TABLE pkg_trunk (
  id INT PRIMARY KEY AUTO_INCREMENT, id_provider INT, trunkcode VARCHAR(50), trunkprefix VARCHAR(20),
  providertech VARCHAR(20) DEFAULT 'sip', providerip VARCHAR(80), removeprefix VARCHAR(20), user VARCHAR(80),
  secret VARCHAR(80), host VARCHAR(80), fromuser VARCHAR(80), fromdomain VARCHAR(80), register TINYINT DEFAULT 0, allow VARCHAR(100), status TINYINT DEFAULT 1
);
INSERT INTO pkg_trunk (id, trunkcode, trunkprefix, providerip, user, secret, host, fromuser, fromdomain, register, allow, status) VALUES
 (1, 'voicetrading.com', '00000', 'voicetrading.com', 'vtuser', 'vtsecret', 'sip.voicetrading.com', 'sinitphone', 'voicetrading.com', 1, 'g729,alaw,ulaw,gsm', 1),
 (2, 'bridgevoice1',     '',      '204.15.169.91',    '',       '',         '204.15.169.91',        '', '', 0, 'ulaw', 1);

CREATE TABLE pkg_prefix (id INT PRIMARY KEY AUTO_INCREMENT, prefix VARCHAR(20), destination VARCHAR(100));
INSERT INTO pkg_prefix VALUES (1, '2917', 'Eritrea Mobile 1'), (2, '2918805', 'Eritrea Mobile 2'),
 (3, '2918806', 'Eritrea Mobile 3'), (4, '251', 'Ethiopia'), (5, '491', 'Germany Mobile'), (6, '44', 'UK');

CREATE TABLE pkg_rate (
  id INT PRIMARY KEY AUTO_INCREMENT, id_plan INT, id_prefix INT, id_trunk_group INT, rateinitial DECIMAL(15,5),
  initblock INT, billingblock INT, connectcharge DECIMAL(15,5) DEFAULT 0, status TINYINT DEFAULT 1
);
INSERT INTO pkg_rate (id, id_plan, id_prefix, id_trunk_group, rateinitial, initblock, billingblock) VALUES
 (1, 1, 1, 1, 0.21, 1, 1), (2, 1, 2, 1, 0.21, 1, 1), (3, 1, 3, 1, 0.21, 1, 1),
 (4, 1, 4, 1, 0.21, 1, 1), (5, 1, 5, 1, 0.10, 1, 1),
 (6, 2, 6, 1, 0.05, 1, 1);  -- another plan nobody uses

CREATE TABLE pkg_cdr (
  id INT PRIMARY KEY AUTO_INCREMENT, id_user INT, id_plan INT, id_trunk INT, id_prefix INT, src VARCHAR(40),
  calledstation VARCHAR(40), uniqueid VARCHAR(40), starttime DATETIME, sessiontime INT, real_sessiontime INT,
  sessionbill DECIMAL(15,5), buycost DECIMAL(15,5), terminatecauseid INT
);
INSERT INTO pkg_cdr (id, id_user, id_plan, id_trunk, id_prefix, src, calledstation, uniqueid, starttime, sessiontime, sessionbill, terminatecauseid) VALUES
 (101, 2, 1, 1, 5, '4917000001', '491701234567', '1700000000.1', '2026-11-01 12:00:00', 21, 0.03500, 1),
 (102, 2, 1, 1, 1, '4917000001', '2917123456',  '1700000000.2', '2026-11-02 12:00:00', 600, 2.10000, 1),
 (103, 3, 1, 1, 4, '4917000002', '251911223344','1700000000.3', '2026-11-03 12:00:00', 1, 0.00350, 1),
 (104, 99, 1, 1, 4, 'ghost',     '251911223344','1700000000.4', '2026-11-04 12:00:00', 5, 0.01750, 1);

CREATE TABLE pkg_refill (
  id INT PRIMARY KEY AUTO_INCREMENT, id_user INT, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, credit DECIMAL(15,5),
  description TEXT, refill_type TINYINT DEFAULT 0, payment TINYINT DEFAULT 1
);
INSERT INTO pkg_refill (id, id_user, date, credit, description, refill_type, payment) VALUES
 (201, 2, '2025-01-05 09:00:00', 25.00, 'cash', 0, 1),
 (202, 3, '2025-02-05 09:00:00', 30.00, 'PAYPAL PENDING', 1, 0);
