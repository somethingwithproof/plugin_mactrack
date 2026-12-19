<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * Covers mactrack_rebuild_aggregated_ports() and its schema helper, which
 * rename mac_track_aggregated_ports aside, recreate the modified table, copy
 * it back one scan date at a time with normalized MAC addresses, and drop the
 * old table once every date has been copied.
 */
if (!defined('wm_test_aggregated_ports_rebuild_test_KEY_COLUMNS')) {
	define('wm_test_aggregated_ports_rebuild_test_KEY_COLUMNS', ['port_number', 'mac_address', 'ip_address', 'device_id', 'site_id', 'vlan_id', 'authorized']);
}

function wm_test_aggregated_ports_rebuild_test_stubTable(string $table, bool $exists) {
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW TABLES LIKE '$table'", $exists ? [['t' => $table]] : []);
	}

function wm_test_aggregated_ports_rebuild_test_stubShowIndexes(string $table, array $rows) {
		mactrack_test_queue_return_for('db_fetch_assoc', "SHOW INDEXES FROM $table", $rows);
	}

function wm_test_aggregated_ports_rebuild_test_stubUniqueKey(string $table, int $non_unique) {
		$rows = [];

		foreach (wm_test_aggregated_ports_rebuild_test_KEY_COLUMNS as $i => $column) {
			$rows[] = ['Key_name' => 'port_number', 'Non_unique' => $non_unique, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
		}

		mactrack_test_queue_return_for('db_fetch_assoc_prepared', "SHOW INDEX FROM $table WHERE Key_name = ?", $rows);
	}

function wm_test_aggregated_ports_rebuild_test_stubColumnType(string $type) {
		mactrack_test_queue_return_for('db_fetch_row_prepared', 'SHOW COLUMNS FROM mac_track_aggregated_ports LIKE', ['Field' => 'col', 'Type' => $type]);
	}

function wm_test_aggregated_ports_rebuild_test_stubSourceCount(int $count) {
		mactrack_test_queue_return_for('db_fetch_cell', 'COUNT(*) FROM mac_track_aggregated_ports_upgrade', (string) $count);
	}

function wm_test_aggregated_ports_rebuild_test_stubLock() {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
	}

function wm_test_aggregated_ports_rebuild_test_callsMatching(string $fragment) {
		return array_values(array_filter(
			array_column($GLOBALS['__test_db_calls'], 'sql'),
			static fn ($sql) => strpos((string) preg_replace('/\s+/', ' ', $sql), $fragment) !== false
		));
	}

beforeAll(function () {
		TestCase::loadPluginSource('setup.php');
		TestCase::loadPluginSource('includes/database.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('already rebuilt with healthy key is ano op', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'on');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('GET_LOCK'))->toBe([]);
	});

it('completion flag does not hide adrained work table', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'on');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(0);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO mac_track_aggregated_ports'))->toBe([]);
	});

it('completed flag still defers when cleanup fails', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'on');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(0);
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		wm_test_aggregated_ports_rebuild_test_stubShowIndexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
		// The port-number column is widened before the drained table is dropped.
		mactrack_test_queue_return('db_execute', true);
		mactrack_test_queue_return('db_execute', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RELEASE_LOCK'))->toHaveCount(1);
	});

it('completed flag does not discard uncopied rows', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'on');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(7);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE'))->toBe([]);
	});

it('already rebuilt repairs anon unique key', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'on');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 1);
		wm_test_aggregated_ports_rebuild_test_stubLock();

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
	});

it('no aggregated table records completion', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', false);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->toBe('on');
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
	});

it('lock contention defers the rebuild', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('concurrent completion is detected after locking', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		// Flag reads off before the lock, then on just after acquiring it.
		mactrack_test_queue_return('read_config_option', '');
		mactrack_test_queue_return('read_config_option', 'on');

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RELEASE_LOCK'))->toHaveCount(1);
	});

it('rebuild renames copies per scan date and drops', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		// row_id/port_number still on the legacy types, so both are widened.
		wm_test_aggregated_ports_rebuild_test_stubColumnType('int(10) unsigned');
		// The destination key is already unique, so normalization passes.
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		// One scan date to copy.
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();

		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE mac_track_aggregated_ports TO mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ALTER TABLE mac_track_aggregated_ports_upgrade ADD INDEX `date_last`'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('MODIFY COLUMN row_id bigint(20)'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('MODIFY COLUMN port_number varchar(30)'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO mac_track_aggregated_ports'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ON DUPLICATE KEY UPDATE count_rec = mac_track_aggregated_ports.count_rec + VALUES(count_rec)'))->toHaveCount(1);
		// The newer survivor's descriptive fields win on a merge.
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('port_name = VALUES(port_name)'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DELETE FROM'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRANSACTION'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->toBe('on');
	});

it('rebuild resumes without renaming when the source exists', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', false);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		// The destination is already on the target column types (no ALTER).
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		// Source already carries the date_last index, so it is not re-added.
		wm_test_aggregated_ports_rebuild_test_stubShowIndexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(0);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();

		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('CREATE TABLE mac_track_aggregated_ports LIKE mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ADD INDEX `date_last`'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('MODIFY COLUMN row_id'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
	});

it('rebuild aborts when the unique key cannot be established', function () {
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(0);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		// Key stays non-unique even after the ADD attempt (simulates a failed
		// ALTER) and the existing key is present, so it is dropped first.
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 1);
		wm_test_aggregated_ports_rebuild_test_stubShowIndexes('mac_track_aggregated_ports', [['Key_name' => 'port_number']]);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();

		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP INDEX port_number'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ADD UNIQUE INDEX `port_number`'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO mac_track_aggregated_ports'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS'))->toBe([]);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('rebuild returns false on acopy failure', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
		mactrack_test_queue_return_for('db_execute_prepared', 'INSERT INTO mac_track_aggregated_ports', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('ROLLBACK'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS'))->toBe([]);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('rebuild defers when scan dates cannot be read from anon empty source', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		// The scan-date lookup returns no dates (default), but the
		// COUNT still reports rows, so the source is not dropped.
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(5);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS'))->toBe([]);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('rebuild defers while apoller is running', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		// A non-stale mactrack/master poller process is registered.
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM processes', [['started' => 100, 'now' => 150, 'timeout' => 3600]]);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toBe([]);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('poller running false without aprocesses table', function () {
		mactrack_test_queue_return('db_table_exists', false);

		expect(mactrack_poller_running())->toBeFalse();
	});

it('poller running ignores stale registrations', function () {
		mactrack_test_queue_return('db_table_exists', true);
		mactrack_test_queue_return_for('db_fetch_assoc_prepared', 'FROM processes', [['started' => 0, 'now' => 100000, 'timeout' => 300]]);

		expect(mactrack_poller_running())->toBeFalse();
	});

it('rebuild retries when dropping the drained source fails', function () {
		// Resume shape (source present, destination missing) keeps the db_execute
		// sequence to CREATE then DROP, so only the drop is forced to fail.
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', false);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubColumnType('bigint(20) unsigned');
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		wm_test_aggregated_ports_rebuild_test_stubShowIndexes('mac_track_aggregated_ports_upgrade', [['Key_name' => 'date_last']]);
		wm_test_aggregated_ports_rebuild_test_stubSourceCount(0);
		// CREATE TABLE and the single column MODIFY succeed; DROP TABLE fails.
		mactrack_test_queue_return('db_execute', true);
		mactrack_test_queue_return('db_execute', true);
		mactrack_test_queue_return('db_execute', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE IF EXISTS mac_track_aggregated_ports_upgrade'))->toHaveCount(1);
		expect(read_config_option('mt_aggregated_ports_rebuilt'))->not->toBe('on');
	});

it('retry clears only the derived table before replaying an intact source', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'copying');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		$calls = array_column($GLOBALS['__test_db_calls'], 'sql');
		$truncate = array_search('TRUNCATE TABLE mac_track_aggregated_ports', $calls, true);
		$copy = array_search(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO mac_track_aggregated_ports')[0], $calls, true);
		expect($truncate)->not->toBeFalse();
		expect($copy)->not->toBeFalse();
		expect($truncate)->toBeLessThan($copy);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DELETE FROM'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRANSACTION'))->toBe([]);
	});

it('retry stops before copying when destination cannot be cleared', function () {
		set_config_option('mt_aggregated_ports_rebuilt', 'copying');
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
		mactrack_test_queue_return_for('db_execute_prepared', 'TRUNCATE TABLE', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE'))->toBe([]);
	});

it('unmarked legacy tables are kept for recovery', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '1');

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRUNCATE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('DROP TABLE'))->toBe([]);
	});

it('unmarked source can restart when the destination is empty', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		wm_test_aggregated_ports_rebuild_test_stubUniqueKey('mac_track_aggregated_ports', 0);
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '0');

		expect(mactrack_rebuild_aggregated_ports())->toBeTrue();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRUNCATE TABLE'))->toHaveCount(1);
	});

it('failed rename leaves the original table untouched', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', false);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		mactrack_test_queue_return('db_execute', false);

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('RENAME TABLE'))->toHaveCount(1);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('SELECT DISTINCT date_last'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRUNCATE TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO'))->toBe([]);
	});

it('failed restart marker does not modify legacy tables', function () {
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports_upgrade', true);
		wm_test_aggregated_ports_rebuild_test_stubTable('mac_track_aggregated_ports', true);
		wm_test_aggregated_ports_rebuild_test_stubLock();
		mactrack_test_queue_return_for('db_fetch_assoc', 'SELECT DISTINCT date_last', [['date_last' => '2024-01-01 00:00:00']]);
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'SELECT EXISTS(SELECT 1 FROM mac_track_aggregated_ports LIMIT 1)', '0');
		foreach (['', '', '', ''] as $value) {
			mactrack_test_queue_return('read_config_option', $value);
		}

		expect(mactrack_rebuild_aggregated_ports())->toBeFalse();
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('TRUNCATE TABLE'))->toBe([]);
		expect(wm_test_aggregated_ports_rebuild_test_callsMatching('INSERT INTO'))->toBe([]);
	});
