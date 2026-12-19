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
 * End-to-end coverage of the install/upgrade entry points that wire into
 * mactrack_ensure_default_site() (issue#357): a full mactrack_setup_database()
 * run (every table, plus device-type seeding) followed by the Default-site
 * seed, exercised the way plugin_mactrack_install()/mactrack_check_upgrade()
 * actually call it, rather than the seeding function in isolation.
 */
beforeAll(function () {
		TestCase::loadPluginSource('includes/database.php');
		TestCase::loadPluginSource('setup.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('operator initiated install seeds the default site once', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');
		mactrack_test_queue_return('db_fetch_cell_prepared', '1');
		mactrack_test_queue_return('db_execute_prepared', true);

		expect(mactrack_setup_table_new(true))->toBeTrue();
		expect(read_config_option('mt_default_site_seed_pending'))->toBe('off');

		$inserted = array_filter(
			array_column($GLOBALS['__test_db_calls'], 'sql'),
			static fn ($sql) => strpos($sql, 'INSERT INTO mac_track_sites') !== false
		);
		expect($inserted)->toHaveCount(1);
	});

it('reentering upgrade after asuccessful seed does not insert again', function () {
		// The site already exists (e.g. install already succeeded); a later
		// automatic upgrade check must not attempt another insert.
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');

		expect(mactrack_setup_table_new(false))->toBeTrue();

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			expect($call['sql'])->not->toContain('INSERT INTO mac_track_sites');
			expect($call['sql'])->not->toContain('GET_LOCK');
		}
	});

it('an operator initiated reinstall clears aprior backoff even while throttled', function () {
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_attempts', '4');
		set_config_option('mt_default_site_seed_next_retry', (string) (time() + 3600));

		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');
		mactrack_test_queue_return('db_fetch_cell_prepared', '1');
		mactrack_test_queue_return('db_execute_prepared', true);

		expect(mactrack_setup_table_new(true))->toBeTrue();
		expect(read_config_option('mt_default_site_seed_pending'))->toBe('off');
	});

it('an automatic upgrade preserves aprior backoff window', function () {
		$future = (string) (time() + 3600);
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_attempts', '2');
		set_config_option('mt_default_site_seed_next_retry', $future);

		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '0');

		expect(mactrack_setup_table_new(false))->toBeFalse();
		expect(read_config_option('mt_default_site_seed_pending'))->toBe('on');
		expect(read_config_option('mt_default_site_seed_next_retry'))->toBe($future);

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			expect($call['sql'])->not->toContain('GET_LOCK');
		}
	});

it('install returns the seed result for the caller to act', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');

		expect(plugin_mactrack_install())->toBeFalse();
		expect(read_config_option('mt_default_site_seed_pending'))->toBe('on');
	});
