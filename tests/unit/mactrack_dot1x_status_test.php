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
 * Unit coverage for the 802.1x status helpers in lib/mactrack_functions.php:
 * the status legend map, the failure-status set, the failure predicate, and
 * the 'statuses' request-value token parser. These drive the dot1x multi-select
 * Status filter and the failure-only status pills, so a future status-code or
 * failure-set change surfaces here.
 */
beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

beforeEach(function () {
	mactrack_test_reset();
});

it('_legend_exposes_the_seven_status_codes', function () {
		expect(array_map('intval', array_keys(mactrack_dot1x_status_legend())))->toBe([1, 2, 3, 4, 5, 6, 7]);
	});

it('_failure_statuses_are_the_two_failed_states', function () {
		expect(mactrack_dot1x_failure_statuses())->toBe([5, 7]);
	});

it('_status_is_failure_true_for_failed_states', function () {
		expect(mactrack_dot1x_status_is_failure(5))->toBeTrue();
		expect(mactrack_dot1x_status_is_failure(7))->toBeTrue();
		expect(mactrack_dot1x_status_is_failure('5'))->toBeTrue();
	});

it('_status_is_failure_false_for_other_states', function () {
		foreach ([0, 1, 2, 3, 4, 6, 99] as $status) {
			expect(mactrack_dot1x_status_is_failure($status))->toBeFalse();
		}
	});

it('_parse_accepts_every_status_code', function () {
		expect(mactrack_parse_dot1x_status_tokens('1,2,3,4,5,6,7'))->toBe([1, 2, 3, 4, 5, 6, 7]);
	});

it('_parse_preserves_request_order', function () {
		expect(mactrack_parse_dot1x_status_tokens('7,5,3'))->toBe([7, 5, 3]);
	});

it('_parse_deduplicates_while_keeping_first_occurrence', function () {
		expect(mactrack_parse_dot1x_status_tokens('5,7,5'))->toBe([5, 7]);
	});

it('_parse_trims_surrounding_whitespace', function () {
		expect(mactrack_parse_dot1x_status_tokens(' 1 , 7 '))->toBe([1, 7]);
	});

it('_parse_drops_out_of_range_and_non_numeric_tokens', function () {
		expect(mactrack_parse_dot1x_status_tokens('0,8,99,bogus,5'))->toBe([5]);
	});

it('_parse_empty_string_returns_empty_list', function () {
		expect(mactrack_parse_dot1x_status_tokens(''))->toBe([]);
	});

it('_parse_null_returns_empty_list', function () {
		expect(mactrack_parse_dot1x_status_tokens(null))->toBe([]);
	});

it('_parse_all_invalid_returns_empty_list', function () {
		expect(mactrack_parse_dot1x_status_tokens('bogus,,0,9'))->toBe([]);
	});
