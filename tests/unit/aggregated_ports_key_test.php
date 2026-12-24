<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * Covers the repair of the mac_track_aggregated_ports `port_number` unique
 * key. The 4.9 upgrade recreated it as a plain index on every upgrade, so
 * poller passes inserted duplicate rows and Cacti's table refresh then
 * failed with "Duplicate entry ... for key 'port_number'".
 */
if (!defined('wm_test_aggregated_ports_key_test_KEY_COLUMNS')) {
	define('wm_test_aggregated_ports_key_test_KEY_COLUMNS', ['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id', 'authorized']);
}

function wm_test_aggregated_ports_key_test_keyRows(int $non_unique, array $columns = wm_test_aggregated_ports_key_test_KEY_COLUMNS) {
		$rows = [];

		foreach ($columns as $i => $column) {
			$rows[] = ['Key_name' => 'port_number', 'Non_unique' => $non_unique, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
		}

		return $rows;
	}

function wm_test_aggregated_ports_key_test_givenKey(array $rows) {
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['Tables_in_cacti' => 'mac_track_aggregated_ports']]);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?', $rows);
		mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW INDEXES FROM mac_track_aggregated_ports', $rows);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
	}

function wm_test_aggregated_ports_key_test_callIndex(string $fragment) {
		foreach ($GLOBALS['__test_db_calls'] as $i => $call) {
			if (strpos(preg_replace('/\s+/', ' ', $call['sql']), $fragment) !== false) {
				return $i;
			}
		}

		return null;
	}

function wm_test_aggregated_ports_key_test_callsMatching(string $fragment) {
		return array_values(array_filter(
			array_column($GLOBALS['__test_db_calls'], 'sql'),
			static fn ($sql) => strpos($sql, $fragment) !== false
		));
	}

function wm_test_aggregated_ports_key_test_givenUpgradeFixtures() {
		mactrack_test_queue_return('db_fetch_cell', '0');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');
		mactrack_test_queue_return_for('db_fetch_assoc', 'SHOW COLUMNS FROM mac_track_ips', [
			['Field' => 'port_number', 'Type' => 'varchar(30)'],
		]);
	}

beforeAll(function () {
		TestCase::loadPluginSource('includes/database.php');
		TestCase::loadPluginSource('setup.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('intact unique key is left alone', function () {
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));

		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
		expect(wm_test_aggregated_ports_key_test_callIndex('GET_LOCK'))->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callsMatching('ALTER TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callsMatching('DELETE'))->toBe([]);
	});

it('non unique key is deduped before the unique key is rebuilt', function () {
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));

		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();

		$order = [
			wm_test_aggregated_ports_key_test_callIndex('GET_LOCK'),
			wm_test_aggregated_ports_key_test_callIndex('BEGIN'),
			wm_test_aggregated_ports_key_test_callIndex('SUM(count_rec) AS count_rec'),
			wm_test_aggregated_ports_key_test_callIndex('DELETE a FROM mac_track_aggregated_ports'),
			wm_test_aggregated_ports_key_test_callIndex('COMMIT'),
			wm_test_aggregated_ports_key_test_callIndex('ALTER TABLE mac_track_aggregated_ports'),
			wm_test_aggregated_ports_key_test_callIndex('RELEASE_LOCK'),
		];

		expect($order)->not->toContain(null);
		$sorted = $order;
		sort($sorted);
		expect($order)->toBe($sorted, 'Merge must commit before the unique key is rebuilt, inside the lock');

		$merge = wm_test_aggregated_ports_key_test_callsMatching('SUM(count_rec)')[0];
		expect($merge)->toContain('GROUP BY ' . implode(', ', wm_test_aggregated_ports_key_test_KEY_COLUMNS));
		expect($merge)->toContain('MIN(first_scan_date)');
		expect($merge)->toContain('MAX(date_last)');

		$delete = wm_test_aggregated_ports_key_test_callsMatching('DELETE a FROM')[0];
		expect($delete)->toContain('a.authorized = d.authorized');
		expect($delete)->toContain('a.row_id < d.keep_id');

		expect(wm_test_aggregated_ports_key_test_callsMatching('ALTER TABLE'))->toBe(['ALTER TABLE mac_track_aggregated_ports DROP INDEX `port_number`, ADD UNIQUE INDEX `port_number` (`' . implode('`, `', wm_test_aggregated_ports_key_test_KEY_COLUMNS) . '`)']);
		expect($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: Restored the mac_track_aggregated_ports unique key');
	});

it('unique key over the wrong columns is rebuilt', function () {
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0, ['port_number', 'mac_address', 'device_id']));

		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
		expect(wm_test_aggregated_ports_key_test_callsMatching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
	});

it('missing key is added without adrop', function () {
		wm_test_aggregated_ports_key_test_givenKey([]);

		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
		expect(wm_test_aggregated_ports_key_test_callsMatching('ALTER TABLE'))->toBe(['ALTER TABLE mac_track_aggregated_ports ADD UNIQUE INDEX `port_number` (`' . implode('`, `', wm_test_aggregated_ports_key_test_KEY_COLUMNS) . '`)']);
	});

it('missing table is left to the installer', function () {
		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
		expect(wm_test_aggregated_ports_key_test_callIndex('SHOW INDEX FROM'))->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callIndex('GET_LOCK'))->toBeNull();
	});

it('concurrent repair is skipped while another request holds the lock', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));

		expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
		expect(wm_test_aggregated_ports_key_test_callIndex('BEGIN'))->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callIndex('RELEASE_LOCK'))->toBeNull();
	});

it('repair finished by another request while waiting is not repeated', function () {
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports'", [['Tables_in_cacti' => 'mac_track_aggregated_ports']]);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return('db_fetch_assoc_prepared', wm_test_aggregated_ports_key_test_keyRows(1)); // before the lock
		mactrack_test_queue_return('db_fetch_assoc_prepared', wm_test_aggregated_ports_key_test_keyRows(0)); // after the lock

		expect(mactrack_repair_aggregated_ports_key())->toBeTrue();
		expect(wm_test_aggregated_ports_key_test_callIndex('BEGIN'))->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callsMatching('ALTER TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callIndex('RELEASE_LOCK'))->not->toBeNull();
	});

it('failed merge rolls back and keeps the key', function () {
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));
		mactrack_test_queue_return('db_execute_prepared', false); // merge UPDATE

		expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
		expect(wm_test_aggregated_ports_key_test_callIndex('ROLLBACK'))->not->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callIndex('DELETE a FROM'))->toBeNull();
		expect(wm_test_aggregated_ports_key_test_callsMatching('ALTER TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callIndex('RELEASE_LOCK'))->not->toBeNull();
	});

it('failed key rebuild is reported', function () {
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));

		foreach ([true, true, false] as $result) { // UPDATE, DELETE, ALTER
			mactrack_test_queue_return('db_execute_prepared', $result);
		}

		expect(mactrack_repair_aggregated_ports_key())->toBeFalse();
		expect($GLOBALS['__test_cacti_log'])->toContain('MACTRACK: Could not restore the mac_track_aggregated_ports unique key');
		expect(wm_test_aggregated_ports_key_test_callIndex('RELEASE_LOCK'))->not->toBeNull();
	});

it('separator migration normalizes satellite tables and delegates the aggregated table', function () {
		wm_test_aggregated_ports_key_test_givenUpgradeFixtures();
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));

		mactrack_database_upgrade();

		expect(read_config_option('mt_mac_separators_removed'))->toBe('on');
		expect(wm_test_aggregated_ports_key_test_callsMatching('UPDATE mac_track_ports SET mac_address = REPLACE'))->toHaveCount(2);

		// The aggregated-ports table is no longer rewritten in place; the
		// dedicated rebuild renames it aside and repopulates it per scan date.
		expect(wm_test_aggregated_ports_key_test_callsMatching('UPDATE mac_track_aggregated_ports SET mac_address'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callsMatching('RENAME TABLE mac_track_aggregated_ports TO mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	});

it('later upgrades skip the separator migration', function () {
		set_config_option('mt_mac_separators_removed', 'on');
		wm_test_aggregated_ports_key_test_givenUpgradeFixtures();
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));

		mactrack_database_upgrade();

		expect(wm_test_aggregated_ports_key_test_callsMatching('REPLACE(mac_address'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callsMatching('INDEX port_number'))->toBe([]);
		expect(wm_test_aggregated_ports_key_test_callsMatching('INDEX `port_number`'))->toBe([]);
	});

it('upgrade widens an int row id to bigint', function () {
		mactrack_test_queue_return_for('db_fetch_cell', 'COUNT(*) FROM mac_track_aggregated_ports_upgrade', '0');
		wm_test_aggregated_ports_key_test_givenUpgradeFixtures();
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE ?', ['Field' => 'row_id', 'Type' => 'int(10) unsigned']);

		mactrack_database_upgrade();

		expect(wm_test_aggregated_ports_key_test_callsMatching('MODIFY COLUMN row_id'))->toBe(['ALTER TABLE mac_track_aggregated_ports MODIFY COLUMN row_id bigint(20) unsigned NOT NULL auto_increment']);
	});

it('upgrade leaves abigint row id alone', function () {
		wm_test_aggregated_ports_key_test_givenUpgradeFixtures();
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE ?', ['Field' => 'row_id', 'Type' => 'bigint(20) unsigned']);

		mactrack_database_upgrade();

		expect(wm_test_aggregated_ports_key_test_callsMatching('MODIFY COLUMN row_id'))->toBe([]);
	});

it('fresh schema uses abigint row id', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/database.php');

		expect($source)->toContain("['name' => 'row_id', 'unsigned' => true, 'type' => 'bigint(20)'");
		expect($source)->not->toContain("['name' => 'row_id', 'unsigned' => true, 'type' => 'int(10)'");
	});

it('check upgrade launches the background upgrade when the key is not unique', function () {
		$info = plugin_mactrack_version();
		set_config_option('path_php_binary', PHP_BINARY);
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));

		mactrack_check_upgrade();

		$launches = array_values(array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background'));

		expect($launches)->toHaveCount(1);
		expect($launches[0]['params'][0])->toContain('upgrade_database.php');
		expect(read_config_option('mt_db_upgrade_notified'))->toBe('on');
		expect(wm_test_aggregated_ports_key_test_callIndex('UPDATE plugin_config'))->toBeNull();
	});

it('check upgrade leaves adisabled plugin alone', function () {
		$info = plugin_mactrack_version();
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 0]);
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(1));

		mactrack_check_upgrade();

		expect(wm_test_aggregated_ports_key_test_callIndex('SHOW INDEX FROM mac_track_aggregated_ports WHERE Key_name = ?'))->toBeNull();
	});

it('check upgrade does not relaunch while the upgrade is running', function () {
		set_config_option('path_php_binary', PHP_BINARY);
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', ['version' => '4.8', 'status' => 1]);
		// A registered upgrade process that has not outlived its timeout.
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => getmypid(), 'started' => 100, 'now' => 150, 'timeout' => 86400]);

		mactrack_check_upgrade();

		$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

		expect($launches)->toHaveCount(0);
	});

it('check upgrade does nothing once the upgrade has finished', function () {
		$info = plugin_mactrack_version();
		set_config_option('path_php_binary', PHP_BINARY);
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
		// Realms already cover every file, so the inline realm repair is skipped.
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM plugin_realms', [
			['file' => 'mactrack_view_dashboard.php,mactrack_view_ips.php,mactrack_view_arp.php,mactrack_view_macs.php,mactrack_view_dot1x.php,mactrack_view_sites.php,mactrack_view_devices.php,mactrack_view_interfaces.php,mactrack_view_graphs.php,mactrack_ajax_admin.php,mactrack_devices.php,mactrack_snmp.php,mactrack_sites.php,mactrack_device_types.php,mactrack_utilities.php,mactrack_macwatch.php,mactrack_macauth.php,mactrack_vendormacs.php'],
		]);
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));

		mactrack_check_upgrade();

		$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

		expect($launches)->toHaveCount(0);
		expect(wm_test_aggregated_ports_key_test_callIndex('UPDATE plugin_config'))->toBeNull();
	});

it('check upgrade launches while the rebuild work table remains', function () {
		$info = plugin_mactrack_version();
		set_config_option('path_php_binary', PHP_BINARY);
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', ['version' => $info['version'], 'status' => 1]);
		// The aggregated table is healthy (unique key)...
		wm_test_aggregated_ports_key_test_givenKey(wm_test_aggregated_ports_key_test_keyRows(0));
		// ...but the renamed rebuild work table is still present.
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE 'mac_track_aggregated_ports_upgrade'", [['t' => 'mac_track_aggregated_ports_upgrade']]);

		mactrack_check_upgrade();

		$launches = array_filter($GLOBALS['__test_db_calls'], static fn ($c) => $c['fn'] === 'exec_background');

		expect($launches)->toHaveCount(1);
	});

it('perform upgrade rebuilds aggregated ports before reinstalling', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');
		$body   = substr($source, (int) strpos($source, 'function mactrack_perform_upgrade('));

		$rebuild = strpos($body, 'mactrack_rebuild_aggregated_ports(');
		$install = strpos($body, 'plugin_mactrack_install(false);');

		expect($rebuild)->not->toBeFalse();
		expect($install)->not->toBeFalse();
		expect($rebuild)->toBeLessThan($install);
	});

it('background upgrade not running without aprocesses table', function () {
		mactrack_test_queue_return('db_table_exists', false);

		expect(mactrack_background_upgrade_running())->toBeFalse();
	});

it('background upgrade treats an expired registration as stale', function () {
		mactrack_test_queue_return('db_table_exists', true);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => 7, 'started' => 0, 'now' => 100000, 'timeout' => 300]);

		expect(mactrack_background_upgrade_running())->toBeFalse();
	});

it('background upgrade detects adead worker before its timeout', function () {
		if (!function_exists('posix_kill')) {
			\PHPUnit\Framework\Assert::markTestSkipped('Process liveness requires POSIX support.');
		}

		$child = proc_open([PHP_BINARY, '-r', 'usleep(100000);'], [], $pipes);
		expect($child)->toBeResource();
		$pid = proc_get_status($child)['pid'];
		proc_close($child);
		mactrack_test_queue_return('db_table_exists', true);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => $pid, 'started' => 100, 'now' => 101, 'timeout' => 86400]);

		expect(mactrack_background_upgrade_running())->toBeFalse();
	});

it('background upgrade keeps alive worker registered', function () {
		mactrack_test_queue_return('db_table_exists', true);
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => getmypid(), 'started' => 100, 'now' => 101, 'timeout' => 86400]);

		expect(mactrack_background_upgrade_running())->toBeTrue();
	});

it('background upgrade rejects invalid process identifiers', function () {
		foreach ([0, -1, PHP_INT_MAX] as $pid) {
			mactrack_test_queue_return('db_table_exists', true);
			mactrack_test_queue_return_for('db_fetch_row_prepared', 'FROM processes', ['pid' => $pid, 'started' => 100, 'now' => 101, 'timeout' => 86400]);

			expect(mactrack_background_upgrade_running())->toBeFalse();
		}
	});
