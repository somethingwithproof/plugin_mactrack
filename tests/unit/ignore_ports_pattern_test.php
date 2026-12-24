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
 * The "Ports to Ignore" setting used to be stripped of regular-expression
 * characters before being bound into the Interfaces RLIKE filter, silently
 * breaking any pattern more complex than a plain word list. These tests lock
 * in the validate/predicate/needs-ignore trio that replaced that behavior.
 */
function wm_test_ignore_ports_pattern_test_validPatternProvider() {
		return [
			'default'      => ['(Vlan|Loopback|Null)'],
			'anchored'     => ['^(Gi|Te)[0-9/]+$'],
			'literal tilde' => ['Port~Channel'],
			'escaped tilde' => ['Vlan\\~Trunk'],
		];
	}

function wm_test_ignore_ports_pattern_test_invalidPatternProvider() {
		return [
			'empty'          => [''],
			'null'           => [null],
			'unclosed group' => ['(Vlan'],
			'unclosed class' => ['[a-'],
			'catastrophic backtracking' => ['(a+)+$'],
		];
	}

function wm_test_ignore_ports_pattern_test_needsIgnoreProvider() {
		return [
			'-4, no bandwidth filter' => ['-4', -1, true],
			'-4, with bandwidth'      => ['-4', 70, true],
			'-3, no bandwidth filter' => ['-3', -1, true],
			'-2, no bandwidth filter' => ['-2', -1, false],
			'-2, with bandwidth'      => ['-2', 70, false],
			'-1'                      => ['-1', -1, true],
			'0'                       => ['0', -1, true],
			'1'                       => ['1', -1, true],
			'2'                       => ['2', -1, true],
			'3'                       => ['3', -1, true],
			'7, no bandwidth filter'  => ['7', -1, false],
			'9, no bandwidth filter'  => ['9', -1, false],
			'9, with bandwidth'       => ['9', 70, true],
			'10, no bandwidth filter' => ['10', -1, false],
			'10, with bandwidth'      => ['10', 70, true],
			'11, no bandwidth filter' => ['11', -1, false],
			'11, with bandwidth'      => ['11', 70, true],
		];
	}

beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('valid patterns pass through unchanged', function ($valid) {
		expect(mactrack_validate_ignore_ports_pattern($valid))->toBe($valid);
	})->with(wm_test_ignore_ports_pattern_test_validPatternProvider());

it('invalid patterns fall back to the default', function ($invalid) {
		// A malformed pattern here deliberately makes preg_match() emit a
		// compilation-failure E_WARNING; mactrack_validate_ignore_ports_pattern()
		// already suppresses it with @, but PHPUnit's own error handler (this
		// file's phpunit.xml sets failOnWarning="true") still turns it into a
		// test failure unless we suspend it for the duration of this call.
		set_error_handler(static function () {
			return true;
		}, E_WARNING);

		try {
			expect(mactrack_validate_ignore_ports_pattern($invalid))->toBe('(Vlan|Loopback|Null)');
		} finally {
			restore_error_handler();
		}
	})->with(wm_test_ignore_ports_pattern_test_invalidPatternProvider());

it('predicate binds the configured pattern twice', function () {
		set_config_option('mt_ignorePorts', '(Vlan|Loopback|Null)');

		$params    = [];
		$predicate = mactrack_get_ignore_ports_predicate($params);

		expect($predicate)->toBe('(ifName NOT RLIKE ? AND ifDescr NOT RLIKE ?)');
		expect($params)->toBe(['(Vlan|Loopback|Null)', '(Vlan|Loopback|Null)']);
	});

it('needs ignore matches the issues and bandwidth filter combination', function ($issues, $bwusage, $expected) {
		expect(mactrack_interface_filter_needs_ignore($issues, $bwusage))->toBe($expected);
	})->with(wm_test_ignore_ports_pattern_test_needsIgnoreProvider());

it('interfaces query uses the validated pattern and prepared sql', function () {
		$source = plugin_test_read_source('mactrack_view_interfaces.php');

		expect($source)->toContain('mactrack_get_ignore_ports_predicate($sql_params)');
		expect($source)->toContain('db_fetch_assoc_prepared($sql_query, $sql_params)');
		expect($source)->toContain('db_fetch_cell_prepared($rows_query_string, $sql_params)');
	});
