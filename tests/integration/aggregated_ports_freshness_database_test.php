<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Optional MySQL/MariaDB verification. Supply MACTRACK_TEST_DSN,
 * MACTRACK_TEST_DB_USER and MACTRACK_TEST_DB_PASSWORD. All fixture tables
 * are connection-local temporary tables; installed data is never changed.
 */
if (!defined('wm_test_aggregated_ports_freshness_database_test_PREVIOUS')) {
	define('wm_test_aggregated_ports_freshness_database_test_PREVIOUS', '2026-11-12 01:00:00');
}

if (!defined('wm_test_aggregated_ports_freshness_database_test_CURRENT')) {
	define('wm_test_aggregated_ports_freshness_database_test_CURRENT', '2026-11-13 01:00:00');
}

function wm_test_aggregated_ports_freshness_database_test_device(int $id, int $site, int $status = HOST_UP, string $date = wm_test_aggregated_ports_freshness_database_test_CURRENT, string $disabled = '') {
		test()->db->prepare('INSERT INTO mac_track_devices VALUES (?, ?, ?, ?, ?)')->execute([$id, $site, $status, $disabled, $date]);
	}

function wm_test_aggregated_ports_freshness_database_test_previous(int $id, int $site, string $mac = '001122334455', string $ip = '') {
		test()->db->prepare('INSERT INTO mac_track_aggregated_ports
			(device_id, site_id, mac_address, port_number, ip_address, date_last, first_scan_date)
			VALUES (?, ?, ?, "1", ?, ?, ?)')->execute([$id, $site, $mac, $ip, wm_test_aggregated_ports_freshness_database_test_PREVIOUS, wm_test_aggregated_ports_freshness_database_test_PREVIOUS]);
	}

function wm_test_aggregated_ports_freshness_database_test_observed(int $id, int $site, string $mac = '001122334455', string $date = wm_test_aggregated_ports_freshness_database_test_CURRENT) {
		test()->db->prepare('INSERT INTO mac_track_temp_ports
			(device_id, site_id, mac_address, port_number, scan_date)
			VALUES (?, ?, ?, "1", ?)')->execute([$id, $site, $mac, $date]);
	}

function wm_test_aggregated_ports_freshness_database_test_applyScan(int $site = 0) {
		$GLOBALS['__test_db_calls'] = [];
		expect(mactrack_update_aggregated_ports(wm_test_aggregated_ports_freshness_database_test_CURRENT, $site))->toBeTrue();

		// Execute the production helper's actual statements and bound values.
		foreach ($GLOBALS['__test_db_calls'] as $call) {
			test()->db->prepare($call['sql'])->execute($call['params']);
		}
	}

function wm_test_aggregated_ports_freshness_database_test_vendorNames(string $filter = '') {
		$vendor = mactrack_vendor_name_sql('mti.mac_address');
		$where  = $filter === '' ? '' : ' WHERE ' . $vendor . ' LIKE ' . test()->db->quote('%' . $filter . '%');
		$rows   = test()->db->query("SELECT mti.mac_address, $vendor AS vendor_name
			FROM (SELECT '525400AABBCC' AS mac_address UNION ALL SELECT '520000000001'
				UNION ALL SELECT '001122334455' UNION ALL SELECT 'AABBCCDDEEFF') AS mti
			LEFT JOIN mac_track_oui_database AS mtod ON mtod.vendor_mac = SUBSTRING(mti.mac_address, 1, 6)
			$where")->fetchAll(PDO::FETCH_KEY_PAIR);
		ksort($rows);

		return array_map('strval', $rows);
	}

beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

beforeEach(function () {
	mactrack_test_reset();
		$dsn = getenv('MACTRACK_TEST_DSN');

		if (!$dsn) {
			\PHPUnit\Framework\Assert::markTestSkipped('Set MACTRACK_TEST_DSN to run database integration tests.');
		}

		$this->db = new PDO($dsn, getenv('MACTRACK_TEST_DB_USER'), getenv('MACTRACK_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$this->db->exec("CREATE TEMPORARY TABLE mac_track_aggregated_ports (
			site_id INT NOT NULL, device_id INT NOT NULL,
			hostname VARCHAR(40) NOT NULL DEFAULT '', device_name VARCHAR(100) NOT NULL DEFAULT '',
			vlan_id VARCHAR(5) NOT NULL DEFAULT '', vlan_name VARCHAR(50) NOT NULL DEFAULT '',
			mac_address VARCHAR(20) NOT NULL, vendor_mac VARCHAR(8) DEFAULT NULL,
			ip_address VARCHAR(20) NOT NULL DEFAULT '', dns_hostname VARCHAR(200) DEFAULT NULL,
			port_number VARCHAR(30) NOT NULL, port_name VARCHAR(50) NOT NULL DEFAULT '',
			date_last TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			first_scan_date TIMESTAMP NULL DEFAULT NULL, count_rec INT NOT NULL DEFAULT 1,
			active_last TINYINT NOT NULL DEFAULT 1, authorized TINYINT NOT NULL DEFAULT 0,
			UNIQUE KEY port_number (port_number, mac_address, ip_address, device_id, site_id, vlan_id, authorized)
		) ENGINE=InnoDB");
		$this->db->exec('CREATE TEMPORARY TABLE mac_track_temp_ports LIKE mac_track_aggregated_ports');
		$this->db->exec('ALTER TABLE mac_track_temp_ports
			DROP date_last, DROP first_scan_date, DROP count_rec, DROP active_last,
			ADD scan_date TIMESTAMP NULL DEFAULT NULL');
		$this->db->exec('CREATE TEMPORARY TABLE mac_track_ips (
			site_id INT, mac_address VARCHAR(20), ip_address VARCHAR(20), scan_date TIMESTAMP NULL
		) ENGINE=InnoDB');
		$this->db->exec('CREATE TEMPORARY TABLE mac_track_devices (
			device_id INT, site_id INT, snmp_status INT, disabled VARCHAR(2), last_rundate TIMESTAMP NULL
		) ENGINE=InnoDB');
	});

it('failed empty unscanned and disabled devices keep their last observation', function () {
		wm_test_aggregated_ports_freshness_database_test_device(1, 1, 1);
		wm_test_aggregated_ports_freshness_database_test_device(2, 1);
		wm_test_aggregated_ports_freshness_database_test_device(3, 1, HOST_UP, wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
		wm_test_aggregated_ports_freshness_database_test_device(4, 1, HOST_UP, wm_test_aggregated_ports_freshness_database_test_CURRENT, 'on');

		foreach ([1, 2, 3, 4] as $id) {
			wm_test_aggregated_ports_freshness_database_test_previous($id, 1);
		}

		// Failed, old and disabled scans may have leftover staging rows.
		foreach ([1, 3, 4] as $id) {
			wm_test_aggregated_ports_freshness_database_test_observed($id, 1, 'AABBCCDDEEFF');
		}

		wm_test_aggregated_ports_freshness_database_test_applyScan();
		$rows = $this->db->query('SELECT date_last, active_last FROM mac_track_aggregated_ports WHERE mac_address = "001122334455"')->fetchAll(PDO::FETCH_ASSOC);
		expect($rows)->toHaveCount(4);

		foreach ($rows as $row) {
			expect($row['date_last'])->toBe(wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
			expect((int) $row['active_last'])->toBe(1);
		}
	});

it('site scan leaves other sites and their timestamps untouched', function () {
		foreach ([1, 2] as $site) {
			wm_test_aggregated_ports_freshness_database_test_device($site, $site);
			wm_test_aggregated_ports_freshness_database_test_previous($site, $site);
			wm_test_aggregated_ports_freshness_database_test_observed($site, $site, 'AABBCCDDEEFF');
		}

		wm_test_aggregated_ports_freshness_database_test_applyScan(1);
		$rows = $this->db->query('SELECT site_id, date_last, active_last FROM mac_track_aggregated_ports WHERE mac_address = "001122334455" ORDER BY site_id')->fetchAll(PDO::FETCH_ASSOC);
		expect($rows[0]['date_last'])->toBe(wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
		expect((int) $rows[0]['active_last'])->toBe(0);
		expect($rows[1]['date_last'])->toBe(wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
		expect((int) $rows[1]['active_last'])->toBe(1);
		expect((int) $this->db->query('SELECT COUNT(*) FROM mac_track_aggregated_ports WHERE site_id = 2 AND mac_address = "AABBCCDDEEFF"')->fetchColumn())->toBe(0);
	});

it('layer two without arp is stored and retry does not inflate counts', function () {
		wm_test_aggregated_ports_freshness_database_test_device(1, 1);
		wm_test_aggregated_ports_freshness_database_test_previous(1, 1);
		wm_test_aggregated_ports_freshness_database_test_observed(1, 1);
		wm_test_aggregated_ports_freshness_database_test_applyScan();
		wm_test_aggregated_ports_freshness_database_test_applyScan();
		$row = $this->db->query('SELECT * FROM mac_track_aggregated_ports')->fetch(PDO::FETCH_ASSOC);
		expect($row['ip_address'])->toBe('');
		expect($row['date_last'])->toBe(wm_test_aggregated_ports_freshness_database_test_CURRENT);
		expect($row['first_scan_date'])->toBe(wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
		expect((int) $row['count_rec'])->toBe(2);
		expect((int) $row['active_last'])->toBe(1);
	});

it('addresses stay scoped to the current scan and site', function () {
		wm_test_aggregated_ports_freshness_database_test_device(1, 1);
		wm_test_aggregated_ports_freshness_database_test_observed(1, 1);
		$insert = $this->db->prepare('INSERT INTO mac_track_ips VALUES (?, "001122334455", ?, ?)');
		$insert->execute([1, '192.0.2.1', wm_test_aggregated_ports_freshness_database_test_CURRENT]);
		$insert->execute([1, '192.0.2.1', wm_test_aggregated_ports_freshness_database_test_CURRENT]);
		$insert->execute([1, '192.0.2.2', wm_test_aggregated_ports_freshness_database_test_CURRENT]);
		$insert->execute([2, '198.51.100.1', wm_test_aggregated_ports_freshness_database_test_CURRENT]);
		$insert->execute([1, '192.0.2.99', wm_test_aggregated_ports_freshness_database_test_PREVIOUS]);
		wm_test_aggregated_ports_freshness_database_test_applyScan();
		$rows = $this->db->query('SELECT ip_address, count_rec FROM mac_track_aggregated_ports ORDER BY ip_address')->fetchAll(PDO::FETCH_ASSOC);
		expect(array_column($rows, 'ip_address'))->toBe(['192.0.2.1', '192.0.2.2']);
		expect(array_map('intval', array_column($rows, 'count_rec')))->toBe([1, 1]);
	});

it('old staging rows cannot become current sightings', function () {
		wm_test_aggregated_ports_freshness_database_test_device(1, 1);
		wm_test_aggregated_ports_freshness_database_test_previous(1, 1);
		wm_test_aggregated_ports_freshness_database_test_observed(1, 1, 'AABBCCDDEEFF', wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
		wm_test_aggregated_ports_freshness_database_test_applyScan();
		expect((int) $this->db->query('SELECT COUNT(*) FROM mac_track_aggregated_ports')->fetchColumn())->toBe(1);
		expect($this->db->query('SELECT date_last FROM mac_track_aggregated_ports')->fetchColumn())->toBe(wm_test_aggregated_ports_freshness_database_test_PREVIOUS);
	});

it('every fifty two address is named except the registered kvm prefix', function () {
		$this->db->exec('CREATE TEMPORARY TABLE mac_track_oui_database (vendor_mac VARCHAR(8) NOT NULL, vendor_name VARCHAR(100) NOT NULL DEFAULT "", PRIMARY KEY (vendor_mac)) ENGINE=InnoDB');
		$this->db->exec("INSERT INTO mac_track_oui_database VALUES ('525400', 'Virtual/KVM Host'), ('001122', 'Acme')");

		expect(wm_test_aggregated_ports_freshness_database_test_vendorNames())->toBe([
			'001122334455' => 'Acme',
			'520000000001' => 'Locally Admined MAC',
			'525400AABBCC' => 'Virtual/KVM Host',
			'AABBCCDDEEFF' => '',
		]);
		expect(wm_test_aggregated_ports_freshness_database_test_vendorNames('Locally Admin'))->toBe(['520000000001' => 'Locally Admined MAC']);
		expect(wm_test_aggregated_ports_freshness_database_test_vendorNames('KVM'))->toBe(['525400AABBCC' => 'Virtual/KVM Host']);
	});
