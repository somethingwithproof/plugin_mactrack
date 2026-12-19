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
 * Unit coverage for mactrack_parse_status_tokens() in
 * lib/mactrack_functions.php. This allowlist parser is the sole gate between
 * the 'statuses' request value and the SQL status filter, so these cases pin
 * its contract: only legend classes survive, order is preserved, duplicates
 * collapse, and empty/invalid input yields an empty list (no filtering). The
 * allowlist is derived from mactrack_interface_status_legend(), so adding a
 * legend state without updating these expectations will surface here.
 */
beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('_accepts_every_legend_class', function () {
		$valid = array_keys(mactrack_interface_status_legend());

		expect(mactrack_parse_status_tokens(implode(',', $valid)))->toBe($valid);
	});

it('_preserves_request_order', function () {
		expect(mactrack_parse_status_tokens('int_down,int_up,int_errors'))->toBe(['int_down', 'int_up', 'int_errors']);
	});

it('_deduplicates_while_keeping_first_occurrence', function () {
		expect(mactrack_parse_status_tokens('int_up,int_errors,int_up'))->toBe(['int_up', 'int_errors']);
	});

it('_trims_surrounding_whitespace', function () {
		expect(mactrack_parse_status_tokens(' int_up , int_down '))->toBe(['int_up', 'int_down']);
	});

it('_drops_unknown_tokens', function () {
		expect(mactrack_parse_status_tokens('int_up,bogus,DROP TABLE,int_discards'))->toBe(['int_up', 'int_discards']);
	});

it('_empty_string_returns_empty_list', function () {
		expect(mactrack_parse_status_tokens(''))->toBe([]);
	});

it('_null_returns_empty_list', function () {
		expect(mactrack_parse_status_tokens(null))->toBe([]);
	});

it('_all_invalid_returns_empty_list', function () {
		expect(mactrack_parse_status_tokens('bogus,,int_bogus'))->toBe([]);
	});
