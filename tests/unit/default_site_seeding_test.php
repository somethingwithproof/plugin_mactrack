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
 * mactrack_setup_database() used to guarantee a Default site with a racy
 * "if no rows, INSERT" check, so two workers initializing at once (install
 * + poller, concurrent web requests) could both pass the check and insert
 * duplicate Default sites (issue#357). These tests cover the advisory-lock
 * seeding, the retry/backoff state machine, and the operator-notification
 * escalation that replaced it.
 */
beforeAll(function () {
		TestCase::loadPluginSource('includes/database.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('site configuration exists reflects the row count', function () {
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');
		expect(mactrack_site_configuration_exists())->toBeFalse();

		mactrack_test_queue_return('db_fetch_cell_prepared', '2');
		expect(mactrack_site_configuration_exists())->toBeTrue();
	});

it('seed default site skips the lock when asite already exists', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');

		expect(mactrack_seed_default_site())->toBeTrue();

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			expect($call['sql'])->not->toContain('GET_LOCK');
		}
	});

it('seed default site acquires the lock inserts and releases', function () {
		// db_fetch_cell_prepared() is called for the initial COUNT(*), then
		// GET_LOCK, then the post-insert COUNT(*) recheck, then RELEASE_LOCK.
		// GET_LOCK/RELEASE_LOCK are matched (sticky) since each occurs once;
		// the two COUNT(*) calls need different answers, so they go through
		// the plain FIFO queue instead (matched entries are checked first
		// and never match the COUNT(*) SQL, so they don't interfere).
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '1');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'RELEASE_LOCK', '1');
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');
		mactrack_test_queue_return('db_fetch_cell_prepared', '1');
		mactrack_test_queue_return('db_execute_prepared', true);

		expect(mactrack_seed_default_site())->toBeTrue();

		$sqlCalls = array_column($GLOBALS['__test_db_calls'], 'sql');
		expect((bool) array_filter($sqlCalls, static fn ($sql) => strpos($sql, 'GET_LOCK') !== false))->toBeTrue();
		expect((bool) array_filter($sqlCalls, static fn ($sql) => strpos($sql, 'INSERT INTO mac_track_sites') !== false))->toBeTrue();
		expect((bool) array_filter($sqlCalls, static fn ($sql) => strpos($sql, 'RELEASE_LOCK') !== false))->toBeTrue();
	});

it('seed default site fails closed when the lock cannot be acquired', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '0');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

		expect(mactrack_seed_default_site())->toBeFalse();

		$sqlCalls = array_column($GLOBALS['__test_db_calls'], 'sql');
		expect((bool) array_filter($sqlCalls, static fn ($sql) => strpos($sql, 'INSERT INTO mac_track_sites') !== false))->toBeFalse();
	});

it('seed default site recovers if another worker won the race', function () {
		// First check: no site. Lock denied. Second check (inside the
		// lock-denied branch): a concurrent worker already inserted one.
		mactrack_test_queue_return('db_fetch_cell_prepared', '0');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');
		mactrack_test_queue_return('db_fetch_cell_prepared', '1');

		expect(mactrack_seed_default_site())->toBeTrue();
	});

it('ensure default site resets retry state on success', function () {
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_attempts', '2');
		set_config_option('mt_default_site_seed_next_retry', (string) (time() - 10));

		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');

		expect(mactrack_ensure_default_site(false))->toBeTrue();

		expect(read_config_option('mt_default_site_seed_pending'))->toBe('off');
		expect(read_config_option('mt_default_site_seed_attempts'))->toBe('0');
		expect(read_config_option('mt_default_site_seed_next_retry'))->toBe('0');
	});

it('ensure default site schedules increasing backoff on repeated failure', function () {
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '0');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'GET_LOCK', '0');

		$before = time();
		expect(mactrack_ensure_default_site(false))->toBeFalse();

		expect(read_config_option('mt_default_site_seed_pending'))->toBe('on');
		expect(read_config_option('mt_default_site_seed_attempts'))->toBe('1');
		expect((int) read_config_option('mt_default_site_seed_next_retry'))->toBeGreaterThanOrEqual($before + 60);
	});

it('ensure default site does not retry before the backoff window elapses', function () {
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_attempts', '1');
		set_config_option('mt_default_site_seed_next_retry', (string) (time() + 3600));

		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '0');

		expect(mactrack_ensure_default_site(false))->toBeFalse();

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			expect($call['sql'])->not->toContain('GET_LOCK');
		}
	});

it('ensure default site clears throttle when the site was repaired manually', function () {
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_attempts', '3');
		set_config_option('mt_default_site_seed_next_retry', (string) (time() + 3600));

		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');

		expect(mactrack_ensure_default_site(false))->toBeTrue();
		expect(read_config_option('mt_default_site_seed_pending'))->toBe('off');
	});

it('retry default site is ano op when nothing is pending', function () {
		set_config_option('mt_default_site_seed_pending', 'off');

		expect(mactrack_retry_default_site())->toBeTrue();
		expect($GLOBALS['__test_db_calls'])->toBe([]);
	});

it('retry default site attempts to seed when pending', function () {
		set_config_option('mt_default_site_seed_pending', 'on');
		set_config_option('mt_default_site_seed_next_retry', '0');
		mactrack_test_queue_return_for('db_fetch_cell_prepared', 'COUNT(*) FROM mac_track_sites', '1');

		expect(mactrack_retry_default_site())->toBeTrue();
	});
