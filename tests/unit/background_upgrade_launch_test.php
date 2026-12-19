<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/**
 * Covers launching the background database-upgrade CLI. exec_background()
 * returns nothing and does nothing for a missing binary, so a launch that
 * could not start used to leave the "upgrading in the background" notice up
 * with nothing running and nothing logged.
 */
function wm_test_background_upgrade_launch_test_script() {
		return test()->base . '/plugins/mactrack/cli/upgrade_database.php';
	}

function wm_test_background_upgrade_launch_test_calls(string $fn) {
		return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === $fn));
	}

beforeAll(function () {
		TestCase::loadPluginSource('includes/database.php');
		TestCase::loadPluginSource('setup.php');
	});

beforeEach(function () {
	mactrack_test_reset();
		$this->base = sys_get_temp_dir() . '/mactrack-launch-' . getmypid();

		if (!is_dir($this->base . '/plugins/mactrack/cli')) {
			mkdir($this->base . '/plugins/mactrack/cli', 0700, true);
		}

		file_put_contents(wm_test_background_upgrade_launch_test_script(), '<?php');

		$this->saved_base                 = $GLOBALS['config']['base_path'];
		$GLOBALS['config']['base_path']   = $this->base;
		$GLOBALS['__test_cacti_log']      = [];

		// No processes table, so no upgrade is registered as running.
		mactrack_test_queue_return('db_table_exists', false);
	});

afterEach(function () {
		$GLOBALS['config']['base_path'] = $this->saved_base;

		if (is_file(wm_test_background_upgrade_launch_test_script())) {
			unlink(wm_test_background_upgrade_launch_test_script());
		}

		rmdir($this->base . '/plugins/mactrack/cli');
		rmdir($this->base . '/plugins/mactrack');
		rmdir($this->base . '/plugins');
		rmdir($this->base);
});

it('no problem when the binary and script exist', function () {
		expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, wm_test_background_upgrade_launch_test_script()))->toBe('');
	});

it('an unset binary is aproblem', function () {
		expect(mactrack_background_upgrade_launch_problem('', wm_test_background_upgrade_launch_test_script()))->toContain('path_php_binary');
	});

it('amissing binary is aproblem', function () {
		$missing = $this->base . '/no-such-php';

		expect(mactrack_background_upgrade_launch_problem($missing, wm_test_background_upgrade_launch_test_script()))->toContain($missing);
	});

it('amissing script is aproblem', function () {
		unlink(wm_test_background_upgrade_launch_test_script());

		expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, wm_test_background_upgrade_launch_test_script()))->toContain('upgrade_database.php');
	});

it('adisabled spawn function is aproblem', function () {
		expect(mactrack_background_upgrade_launch_problem(PHP_BINARY, wm_test_background_upgrade_launch_test_script(), 'mactrack_no_such_spawn'))->toContain('mactrack_no_such_spawn()');
	});

it('alaunchable upgrade starts and raises the running notice', function () {
		set_config_option('path_php_binary', PHP_BINARY);

		mactrack_launch_background_upgrade();

		expect(wm_test_background_upgrade_launch_test_calls('exec_background'))->toHaveCount(1);
		expect(wm_test_background_upgrade_launch_test_calls('exec_background')[0]['sql'])->toBe(PHP_BINARY);
		expect($GLOBALS['__test_cacti_log'])->toBe([]);

		$messages = wm_test_background_upgrade_launch_test_calls('raise_message');
		expect($messages)->toHaveCount(1);
		expect($messages[0]['params'][1])->toBe(MESSAGE_LEVEL_WARN);
		expect($GLOBALS['__test_config_options']['mt_db_upgrade_notified'])->toBe('on');
	});

it('an unlaunchable upgrade logs and gives the manual command', function () {
		set_config_option('path_php_binary', '');

		mactrack_launch_background_upgrade();

		expect(wm_test_background_upgrade_launch_test_calls('exec_background'))->toBe([]);

		expect($GLOBALS['__test_cacti_log'])->toHaveCount(1);
		expect($GLOBALS['__test_cacti_log'][0])->toContain('ERROR');
		expect($GLOBALS['__test_cacti_log'][0])->toContain('path_php_binary');
		expect($GLOBALS['__test_cacti_log'][0])->toContain(wm_test_background_upgrade_launch_test_script());

		$messages = wm_test_background_upgrade_launch_test_calls('raise_message');
		expect($messages)->toHaveCount(1);
		expect($messages[0]['params'][1])->toBe(MESSAGE_LEVEL_ERROR);
		expect($messages[0]['params'][0])->not->toContain('upgrading its database in the background');
		expect($GLOBALS['__test_config_options']['mt_db_upgrade_notified'])->toBe('on');
	});

it('an unlaunchable upgrade is not reported again once notified', function () {
		set_config_option('path_php_binary', '');
		set_config_option('mt_db_upgrade_notified', 'on');

		mactrack_launch_background_upgrade();

		expect(wm_test_background_upgrade_launch_test_calls('exec_background'))->toBe([]);
		expect($GLOBALS['__test_cacti_log'])->toBe([]);
		expect(wm_test_background_upgrade_launch_test_calls('raise_message'))->toBe([]);
	});
