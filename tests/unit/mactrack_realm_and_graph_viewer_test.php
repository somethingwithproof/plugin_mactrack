<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for three regressions seen after upgrading:
 *
 * - The Dashboard returned "401 Permission Denied" because its realm file was
 *   only written on a version change. mactrack_realms_are_stale() lets the
 *   upgrade check heal an install whose realm file lists lag the code.
 * - The Graphs tab fataled with "Call to undefined function
 *   graph_view_has_untemplated_graphs()" because Cacti 1.2.x defines that
 *   helper in graph_view.php, which plugin pages never load.
 * - The MacTrack tab script rewrote whichever main tab was selected instead of
 *   only its own, which could repoint the Console tab at a MacTrack page.
 */
function wm_test_mactrack_realm_and_graph_viewer_test_runCheckUpgrade(array $plugin_config, array $registered) {
		mactrack_test_queue_return('get_current_page', 'index.php');
		mactrack_test_queue_return('db_fetch_row', $plugin_config);
		mactrack_test_queue_return('db_fetch_assoc_prepared', $registered);

		$restore = $GLOBALS['config']['base_path'];
		$base    = sys_get_temp_dir() . '/mactrack-realm-' . uniqid();

		mkdir($base . '/plugins/mactrack/includes', 0777, true);
		mkdir($base . '/plugins/mactrack/lib', 0777, true);
		file_put_contents($base . '/plugins/mactrack/INFO', "[info]\nversion = 9.9.9\nname = mactrack\nlongname = MacTrack\nauthor = x\nhomepage = x\n");
		file_put_contents($base . '/plugins/mactrack/includes/database.php', "<?php\n");
		file_put_contents($base . '/plugins/mactrack/lib/mactrack_functions.php', "<?php\n");
		$GLOBALS['config']['base_path'] = $base;

		try {
			mactrack_check_upgrade();
		} finally {
			$GLOBALS['config']['base_path'] = $restore;
		}
	}

function wm_test_mactrack_realm_and_graph_viewer_test_callsTo(string $fn) {
		return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($fn) {
			return $call['fn'] === $fn;
		}));
	}

function wm_test_mactrack_realm_and_graph_viewer_test_registeredRows() {
		$rows = [];

		foreach (mactrack_realm_definitions() as $files) {
			$rows[] = ['file' => $files];
		}

		return $rows;
	}

beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
		TestCase::loadPluginSource('setup.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('_viewer_realm_protects_the_dashboard', function () {
		$realms = mactrack_realm_definitions();

		expect($realms)->toHaveKey('Mactrack Viewer');
		expect($realms['Mactrack Viewer'])->toContain('mactrack_view_dashboard.php');
		expect($realms['Mactrack Viewer'])->toContain('mactrack_view_graphs.php');
		expect($realms['Mactrack Administrator'])->toContain('mactrack_devices.php');
	});

it('_install_registers_every_realm', function () {
		plugin_mactrack_install(false);

		$registered = [];

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if ($call['fn'] === 'api_plugin_register_realm') {
				$registered[$call['sql']] = $call['params'][0];
			}
		}

		expect($registered)->toBe(mactrack_realm_definitions());
	});

it('_realm_helper_name_satisfies_the_cacti_entrypoint_check', function () {
		expect((new ReflectionFunction('mactrack_install_realms'))->getName())->toMatch('/(install|upgrade|setup)/i');
	});

it('_install_grants_new_realms', function () {
		plugin_mactrack_install(false);

		foreach (wm_test_mactrack_realm_and_graph_viewer_test_callsTo('api_plugin_register_realm') as $call) {
			expect($call['params'][1])->toBeTrue();
		}
	});

it('_same_version_repair_registers_realms_without_granting_access', function () {
		wm_test_mactrack_realm_and_graph_viewer_test_runCheckUpgrade(['version' => '9.9.9', 'status' => 1], []);

		$realms = wm_test_mactrack_realm_and_graph_viewer_test_callsTo('api_plugin_register_realm');

		expect($realms)->toHaveCount(count(mactrack_realm_definitions()));

		foreach ($realms as $call) {
			expect($call['params'][1])->toBeFalse();
		}
	});

it('_same_version_repair_skips_the_full_upgrade', function () {
		wm_test_mactrack_realm_and_graph_viewer_test_runCheckUpgrade(['version' => '9.9.9', 'status' => 1], []);

		expect(wm_test_mactrack_realm_and_graph_viewer_test_callsTo('api_plugin_register_hook'))->toBe([]);

		foreach (wm_test_mactrack_realm_and_graph_viewer_test_callsTo('db_execute_prepared') as $call) {
			expect($call['sql'])->not->toContain('UPDATE plugin_config');
		}
	});

it('_same_version_with_current_realms_registers_nothing', function () {
		wm_test_mactrack_realm_and_graph_viewer_test_runCheckUpgrade(['version' => '9.9.9', 'status' => 1], wm_test_mactrack_realm_and_graph_viewer_test_registeredRows());

		expect(wm_test_mactrack_realm_and_graph_viewer_test_callsTo('api_plugin_register_realm'))->toBe([]);
	});

it('_same_version_repair_ignores_a_disabled_plugin', function () {
		wm_test_mactrack_realm_and_graph_viewer_test_runCheckUpgrade(['version' => '9.9.9', 'status' => 0], []);

		expect(wm_test_mactrack_realm_and_graph_viewer_test_callsTo('api_plugin_register_realm'))->toBe([]);
	});

it('_realms_are_stale_when_the_dashboard_file_is_unregistered', function () {
		$rows                = wm_test_mactrack_realm_and_graph_viewer_test_registeredRows();
		$rows[0]['file']     = str_replace('mactrack_view_dashboard.php,', '', $rows[0]['file']);

		mactrack_test_queue_return('db_fetch_assoc_prepared', $rows);

		expect(mactrack_realms_are_stale())->toBeTrue();
	});

it('_realms_are_current_when_every_file_is_registered', function () {
		mactrack_test_queue_return('db_fetch_assoc_prepared', wm_test_mactrack_realm_and_graph_viewer_test_registeredRows());

		expect(mactrack_realms_are_stale())->toBeFalse();
	});

it('_realms_are_stale_when_none_are_registered', function () {
		mactrack_test_queue_return('db_fetch_assoc_prepared', []);

		expect(mactrack_realms_are_stale())->toBeTrue();
	});

it('_untemplated_graph_helper_reports_true_when_a_graph_exists', function () {
		$GLOBALS['__test_graph_total'] = 3;

		expect(graph_view_has_untemplated_graphs('gt.id IN (1,2)'))->toBeTrue();
		expect($GLOBALS['__test_graph_calls'][0])->toBe(['(gl.graph_template_id = 0) AND gt.id IN (1,2)', '', '1']);
	});

it('_untemplated_graph_helper_reports_false_without_a_restriction', function () {
		expect(graph_view_has_untemplated_graphs())->toBeFalse();
		expect($GLOBALS['__test_graph_calls'][0])->toBe(['(gl.graph_template_id = 0)', '', '1']);
	});

it('_tab_script_only_repoints_the_mactrack_tab', function () {
		ob_start();
		mactrack_tabs();
		$html = (string) ob_get_clean();

		expect($html)->toContain('plugins/mactrack/mactrack_view_');
		expect($html)->not->toContain('.maintabs a.selected');
	});
