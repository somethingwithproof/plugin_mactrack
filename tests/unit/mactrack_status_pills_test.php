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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the interface/dot1x status-pill helpers added to
 * lib/mactrack_functions.php: the show-issues gate, the per-interface active
 * status computation, the graph-existence lookup, and the interface and
 * dot1x pill markup. These pin the behaviour the Status pills and multi-select
 * Status filter rely on so a future legend or status-map change surfaces here.
 */
function wm_test_mactrack_status_pills_test_interfaceRow(array $over = array()) {
		return array_merge([
			'device_id'             => 10,
			'ifIndex'               => 2,
			'device_name'           => 'switch-a',
			'device_type'           => 'cisco',
			'ifName'                => 'Gi1/0/1',
			'ifDescr'               => 'GigabitEthernet1/0/1',
			'ifAlias'               => 'uplink',
			'inBound'               => 5,
			'outBound'              => 7,
			'int_ifHCInOctets'      => 0,
			'int_ifHCOutOctets'     => 0,
			'int_ifInErrors'        => 0,
			'int_ifInDiscards'      => 0,
			'int_ifInUnknownProtos' => 0,
			'int_ifOutErrors'       => 0,
			'int_ifOutDiscards'     => 0,
			'ifInErrors'            => 0,
			'ifInDiscards'          => 0,
			'ifInUnknownProtos'     => 0,
			'ifOutErrors'           => 0,
			'ifOutDiscards'         => 0,
			'ifOperStatus'          => 1,
			'ifLastChange'          => 0,
			'sysUptime'             => 100,
			'last_rundate'          => '2026-01-01 00:00:00',
			'int_errors_present'    => 0,
			'int_discards_present'  => 0,
			'has_graphs'            => 1,
		], $over);
	}

function wm_test_mactrack_status_pills_test_stat(array $over) {
		return array_merge([
			'ifOperStatus'        => 1,
			'ifAlias'             => 'uplink',
			'int_errors_present'  => 0,
			'int_discards_present' => 0,
			'has_graphs'          => 1,
		], $over);
	}

beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

beforeEach(function () {
	mactrack_test_reset();
		$GLOBALS['__test_next_returns']    = array();
		$GLOBALS['__test_matched_returns'] = array();
		$GLOBALS['__test_db_calls']        = array();
		$GLOBALS['__test_request_vars']    = array();
		$GLOBALS['__test_number_format_i18n'] = array();
	});

it('_show_issues_true_on_supported_core', function () {
		expect(mactrack_interfaces_show_issues())->toBeTrue();
	});

it('_legend_exposes_the_six_known_classes', function () {
		expect(array_keys(mactrack_interface_status_legend()))->toBe(['int_up', 'int_up_wo_alias', 'int_errors', 'int_discards', 'int_no_graph', 'int_down']);
	});

it('_has_graphs_false_when_host_empty', function () {
		expect(mactrack_interface_has_graphs(0, 5))->toBeFalse();
	});

it('_has_graphs_true_when_db_reports_a_count', function () {
		mactrack_test_queue_return('db_fetch_cell_prepared', 3);

		expect(mactrack_interface_has_graphs(10, 5))->toBeTrue();
	});

it('_has_graphs_false_when_db_reports_zero', function () {
		mactrack_test_queue_return('db_fetch_cell_prepared', 0);

		expect(mactrack_interface_has_graphs(10, 5))->toBeFalse();
	});

it('_int_statuses_up_with_alias_and_graphs', function () {
		$active = mactrack_int_statuses(wm_test_mactrack_status_pills_test_stat([]));

		expect($active)->toHaveKey('int_up');
		expect($active)->not->toHaveKey('int_up_wo_alias');
		expect($active)->not->toHaveKey('int_errors');
		expect($active)->not->toHaveKey('int_discards');
		expect($active)->not->toHaveKey('int_no_graph');
		expect($active)->not->toHaveKey('int_down');
	});

it('_int_statuses_up_without_alias_with_errors_discards_and_no_graphs', function () {
		$active = mactrack_int_statuses(wm_test_mactrack_status_pills_test_stat([
			'ifAlias'              => '',
			'int_errors_present'   => 1,
			'int_discards_present' => 1,
			'has_graphs'           => 0,
		]));

		expect($active)->toHaveKey('int_up');
		expect($active)->toHaveKey('int_up_wo_alias');
		expect($active)->toHaveKey('int_errors');
		expect($active)->toHaveKey('int_discards');
		expect($active)->toHaveKey('int_no_graph');
	});

it('_int_statuses_down', function () {
		$active = mactrack_int_statuses(wm_test_mactrack_status_pills_test_stat(['ifOperStatus' => 2]));

		expect($active)->toHaveKey('int_down');
		expect($active)->not->toHaveKey('int_up');
	});

it('_int_statuses_falls_back_to_db_when_has_graphs_absent', function () {
		mactrack_test_queue_return('db_fetch_cell_prepared', 0);

		$active = mactrack_int_statuses([
			'ifOperStatus'         => 1,
			'ifAlias'              => 'uplink',
			'int_errors_present'   => 0,
			'int_discards_present' => 0,
			'host_id'              => 10,
			'ifIndex'              => 5,
		]);

		expect($active)->toHaveKey('int_no_graph');
	});

it('_interface_pills_render_only_active_exception_statuses', function () {
		$html = mactrack_interface_status_pills(wm_test_mactrack_status_pills_test_stat([
			'ifAlias'              => '',
			'int_errors_present'   => 1,
			'int_discards_present' => 0,
			'has_graphs'           => 1,
		]));

		expect($html)->toContain('class="mactrackPills"');

		// Only the active exception statuses render, each marked active.
		expect($html)->toContain('data-status="int_up_wo_alias"');
		expect($html)->toContain('data-status="int_errors"');
		expect($html)->toContain('mactrackPillActive');

		// 'Up' is never a pill, and inactive exceptions are omitted.
		expect($html)->not->toContain('data-status="int_up"');
		expect($html)->not->toContain('data-status="int_discards"');
		expect($html)->not->toContain('data-status="int_no_graph"');
		expect($html)->not->toContain('data-status="int_down"');
	});

it('_interface_pills_empty_for_healthy_interface', function () {
		$html = mactrack_interface_status_pills(wm_test_mactrack_status_pills_test_stat([]));

		expect($html)->toContain('class="mactrackPills"');
		expect($html)->not->toContain('mactrackPill ');
		expect($html)->not->toContain('data-status=');
	});

it('_dot1x_pill_renders_for_failure_status', function () {
		$html = mactrack_dot1x_status_pill(['status' => 5]);

		expect($html)->toContain('mactrackPill');
		expect($html)->toContain('data-dot1x-status="5"');
		expect($html)->toContain('dot1x_auth_failed');
	});

it('_dot1x_pill_empty_for_non_failure_status', function () {
		expect(mactrack_dot1x_status_pill(['status' => 2]))->toBe('');
	});

it('_dot1x_pill_empty_for_unknown_status', function () {
		expect(mactrack_dot1x_status_pill(['status' => 99]))->toBe('');
	});

it('_format_dot1x_row_emits_single_status_pill_cell', function () {
		mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);
		set_request_var('scan_date', '1');

		$html = mactrack_format_dot1x_row([
			'scan_date'     => '2026-01-01 00:00:00',
			'max_scan_date' => '2026-01-01 00:00:00',
			'device_id'     => 10,
			'port_number'   => '1',
			'device_name'   => 'switch-a',
			'hostname'      => 'switch-a.example.net',
			'username'      => 'jdoe',
			'status'        => 7,
			'ip_address'    => '10.0.0.5',
			'mac_address'   => '001122334455',
			'ifName'        => 'Gi1/0/1',
			'domain'        => 2,
		]);

		expect($html)->toContain('data-dot1x-status="7"');
		expect(substr_count($html, 'data-dot1x-status='))->toBe(1);
	});

it('_format_interface_row_inserts_issue_pills_after_description', function () {
		mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

		$html = mactrack_format_interface_row(wm_test_mactrack_status_pills_test_interfaceRow());

		$pos_descr = strpos($html, 'GigabitEthernet1/0/1');
		$pos_pill  = strpos($html, 'mactrackPills');
		$pos_alias = strpos($html, '<td>uplink</td>');

		expect($pos_pill)->not->toBeFalse();
		expect($pos_pill)->toBeGreaterThan($pos_descr);
		expect($pos_alias)->toBeGreaterThan($pos_pill);
	});

it('_format_interface_row_totals_render_through_number_format_i18n', function () {
		$GLOBALS['__test_request_vars']['totals'] = 'true';

		mactrack_test_queue_return('db_fetch_row_prepared', ['host_id' => 0, 'disabled' => '']);

		$totals = [
			'ifInErrors'        => 12345,
			'ifInDiscards'      => 23456,
			'ifInUnknownProtos' => 34567,
			'ifOutErrors'       => 45678,
			'ifOutDiscards'     => 56789,
		];

		mactrack_format_interface_row(wm_test_mactrack_status_pills_test_interfaceRow($totals));

		// Assert the five total counters were routed through number_format_i18n()
		// at integer precision, so dropping the formatter (or changing precision)
		// fails the test even though the stub echoes the raw value.
		$calls = array_column($GLOBALS['__test_number_format_i18n'], 'decimals', 'number');

		foreach ($totals as $value) {
			expect($calls)->toHaveKey($value);
			expect($calls[$value])->toBeNull();
		}
	});

it('_mac_auth_pill_authorized_uses_green_class_and_label', function () {
		$html = mactrack_mac_auth_pill(true);

		expect($html)->toContain('class="mactrackPills"');
		expect($html)->toContain('mactrackPill mactrackPillActive mac_authorized');
		expect($html)->toContain('data-mac-authorized="1"');
		expect($html)->toContain('Authorized');
		expect($html)->not->toContain('mac_unauthorized');
	});

it('_mac_auth_pill_unauthorized_uses_red_class_and_label', function () {
		$html = mactrack_mac_auth_pill(false);

		expect($html)->toContain('mac_unauthorized');
		expect($html)->toContain('data-mac-authorized="0"');
		expect($html)->toContain('Unauthorized');
	});
