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
 * mactrack_download_oui_database() must tolerate transient IEEE download
 * failures (for example a refused connection) without letting PHP's file()
 * warning escape to Cacti's error handler, which would log an "ERROR PHP
 * WARNING" and fail CI. These tests drive the helper deterministically with
 * local file paths (success) and unreachable paths (failure) so no network
 * access is required, and they confirm retries, fallback ordering, warning
 * capture, and that import_oui_database() routes through the helper.
 */
function wm_test_mactrack_oui_download_test_writeTempFile(array &$tempFiles, $contents) {
		$path = tempnam(sys_get_temp_dir(), 'mt_oui_');

		file_put_contents($path, $contents);

		$tempFiles[] = $path;

		return $path;
	}

function wm_test_mactrack_oui_download_test_unreachablePath() {
		return sys_get_temp_dir() . '/mt_oui_missing_' . uniqid('', true) . '/oui.txt';
	}

function wm_test_mactrack_oui_download_test_loggedMessages() {
		$messages = [];

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if ($call['fn'] === 'cacti_log') {
				$messages[] = $call['sql'];
			}
		}

		return $messages;
	}

function wm_test_mactrack_oui_download_test_ouiFixture(array &$tempFiles) {
		return wm_test_mactrack_oui_download_test_writeTempFile(
			$tempFiles,
			"AA-BB-CC   (hex)\t\tExample Vendor Inc.\n" .
			"AABBCC     (base 16)\t\tExample Vendor Inc.\n" .
			"\t\t\t\t123 Example Street\n" .
			"\n"
		);
	}

function wm_test_mactrack_oui_download_test_ouiFixtureOf(array &$tempFiles, $count) {
		$contents = '';

		for ($n = 0; $n < $count; $n++) {
			$hex       = strtoupper(sprintf('%06x', $n));
			$contents .= substr($hex, 0, 2) . '-' . substr($hex, 2, 2) . '-' . substr($hex, 4, 2) . "   (hex)\t\tVendor $n\n" .
				"$hex     (base 16)\t\tVendor $n\n" .
				"\t\t\t\tStreet $n\n" .
				"\n";
		}

		return wm_test_mactrack_oui_download_test_writeTempFile($tempFiles, $contents);
	}

function wm_test_mactrack_oui_download_test_replaceBatches() {
		return count(array_filter(wm_test_mactrack_oui_download_test_executedSql(), static function ($sql): bool {
			return strpos($sql, 'REPLACE INTO mac_track_oui_database') !== false;
		}));
	}

function wm_test_mactrack_oui_download_test_executedSql() {
		$sql = [];

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if ($call['fn'] === 'db_execute') {
				$sql[] = $call['sql'];
			}
		}

		return $sql;
	}

function wm_test_mactrack_oui_download_test_importKinds() {
		return ['full list' => ['full'], 'partial fallback list' => ['partial'], 'failed batch' => ['failed']];
	}

beforeAll(function () {
		TestCase::loadPluginSource('lib/mactrack_functions.php');
	});

afterEach(function () {
		foreach ($this->tempFiles as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}

		$this->tempFiles = [];
});

beforeEach(function () {
	$this->tempFiles = [];
	mactrack_test_reset();
});

it('returns file contents on first successful url', function () {
		$path = wm_test_mactrack_oui_download_test_writeTempFile($this->tempFiles, "line one\nline two\n");

		$result = mactrack_download_oui_database([$path]);

		expect($result)->toBe(file($path));
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toBe([], 'a successful download should not log anything');
	});

it('falls back to alternate url when primary fails', function () {
		$bad  = wm_test_mactrack_oui_download_test_unreachablePath();
		$good = wm_test_mactrack_oui_download_test_writeTempFile($this->tempFiles, "aa-bb-cc\n");

		$result = mactrack_download_oui_database([$bad, $good], 1, 0);

		expect($result)->toBe(file($good));

		$messages = wm_test_mactrack_oui_download_test_loggedMessages();
		expect($messages)->toHaveCount(1);
		expect($messages[0])->toContain($bad);
		expect($messages[0])->toContain('INFO:');
	});

it('retries each url the requested number of times', function () {
		$result = mactrack_download_oui_database([wm_test_mactrack_oui_download_test_unreachablePath()], 3, 0);

		expect($result)->toBeFalse();
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toHaveCount(3);
	});

it('returns false when every url and attempt is exhausted', function () {
		$result = mactrack_download_oui_database([wm_test_mactrack_oui_download_test_unreachablePath(), wm_test_mactrack_oui_download_test_unreachablePath()], 2, 0);

		expect($result)->toBeFalse();
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toHaveCount(4);
	});

it('filters out empty urls', function () {
		$good = wm_test_mactrack_oui_download_test_writeTempFile($this->tempFiles, "vendor\n");

		$result = mactrack_download_oui_database(['', $good], 1, 0);

		expect($result)->toBe(file($good));
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toBe([], 'empty URLs must not count as a failed attempt');
	});

it('coerces retries below one to asingle attempt', function () {
		$result = mactrack_download_oui_database([wm_test_mactrack_oui_download_test_unreachablePath()], 0, 0);

		expect($result)->toBeFalse();
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toHaveCount(1);
	});

it('captures the connection warning locally', function () {
		$escaped = false;

		set_error_handler(static function() use (&$escaped): bool {
			$escaped = true;

			return true;
		}, E_WARNING);

		try {
			$result = mactrack_download_oui_database([wm_test_mactrack_oui_download_test_unreachablePath()], 1, 0);
		} finally {
			restore_error_handler();
		}

		expect($result)->toBeFalse();
		expect($escaped)->toBeFalse();

		$messages = wm_test_mactrack_oui_download_test_loggedMessages();
		expect($messages)->toHaveCount(1);
		expect(strtolower($messages[0]))->toContain('failed to open stream');
	});

it('waits between attempts when delay is configured', function () {
		$start = microtime(true);

		$result = mactrack_download_oui_database([wm_test_mactrack_oui_download_test_unreachablePath()], 2, 1);

		$elapsed = microtime(true) - $start;

		expect($result)->toBeFalse();
		expect(wm_test_mactrack_oui_download_test_loggedMessages())->toHaveCount(2);
		expect($elapsed)->toBeGreaterThanOrEqual(1.0);
	});

it('import oui database routes through downloader', function () {
		$fixture = wm_test_mactrack_oui_download_test_writeTempFile(
			$this->tempFiles,
			"AA-BB-CC   (hex)\t\tExample Vendor Inc.\n" .
			"AABBCC     (base 16)\t\tExample Vendor Inc.\n" .
			"\t\t\t\t123 Example Street\n" .
			"\t\t\t\tCity State 12345\n" .
			"\n"
		);

		ob_start();
		import_oui_database('ui', $fixture);
		$output = ob_get_clean();

		expect($output)->toContain('OUI Database Download from IEEE Complete');

		$replaced = false;

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if ($call['fn'] === 'db_execute' && strpos($call['sql'], 'REPLACE INTO mac_track_oui_database') !== false) {
				$replaced = true;

				break;
			}
		}

		expect($replaced)->toBeTrue();
	});

it('reports which url returned the data', function () {
		$bad  = wm_test_mactrack_oui_download_test_unreachablePath();
		$good = wm_test_mactrack_oui_download_test_writeTempFile($this->tempFiles, "aa-bb-cc\n");

		$source = 'stale';
		mactrack_download_oui_database([$bad, $good], 1, 0, $source);
		expect($source)->toBe($good);

		$source = 'stale';
		mactrack_download_oui_database([$bad], 1, 0, $source);
		expect($source)->toBeNull();
	});

it('full list retires missing vendors', function () {
		ob_start();
		import_oui_database('ui', wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 1000), wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		expect(wm_test_mactrack_oui_download_test_executedSql())->toContain('UPDATE mac_track_oui_database SET present=0');
	});

it('nearly empty full list keeps existing vendors', function () {
		$page = wm_test_mactrack_oui_download_test_writeTempFile($this->tempFiles, "<html><body>Access Denied</body></html>\n");

		ob_start();
		import_oui_database('ui', $page, wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		expect(wm_test_mactrack_oui_download_test_executedSql())->not->toContain('UPDATE mac_track_oui_database SET present=0');

		$warnings = array_filter(wm_test_mactrack_oui_download_test_loggedMessages(), static function ($message): bool {
			return strpos($message, 'found only 0 OUI records') !== false;
		});

		expect($warnings)->toHaveCount(1);
	});

it('import writes in batches for every caller', function () {
		$fixture = wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 2500);

		ob_start();
		import_oui_database('web', $fixture, wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		expect(wm_test_mactrack_oui_download_test_replaceBatches())->toBe(3, 'the web import must not send every record in one statement');
	});

it('failed batch keeps existing vendors', function () {
		$fixture = wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 2000);

		mactrack_test_queue_return('db_execute', true);  // UPDATE ... SET present=0
		mactrack_test_queue_return('db_execute', false); // first batch
		mactrack_test_queue_return('db_execute', true);  // second batch

		ob_start();
		import_oui_database('ui', $fixture, wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		$sql = wm_test_mactrack_oui_download_test_executedSql();

		expect(wm_test_mactrack_oui_download_test_replaceBatches())->toBe(2, 'the remaining batches should still be written');
		expect($sql)->not->toContain('DELETE FROM mac_track_oui_database WHERE present=0');
		expect($sql)->toContain('UPDATE mac_track_oui_database SET present=1 WHERE present=0');

		$warnings = array_filter(wm_test_mactrack_oui_download_test_loggedMessages(), static function ($message): bool {
			return strpos($message, 'no vendors were removed') !== false;
		});

		expect($warnings)->toHaveCount(1);
	});

it('full import removes absent vendors', function () {
		ob_start();
		import_oui_database('ui', wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 1000), wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		expect(wm_test_mactrack_oui_download_test_executedSql())->toContain('DELETE FROM mac_track_oui_database WHERE present=0');
	});

it('import adds the known vendors after the delete', function (string $kind) {
		if ($kind === 'failed') {
			mactrack_test_queue_return_for('db_execute', 'REPLACE INTO mac_track_oui_database', false);
		}

		ob_start();
		import_oui_database('ui', wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 1000), $kind === 'partial' ? wm_test_mactrack_oui_download_test_ouiFixtureOf($this->tempFiles, 1000) : wm_test_mactrack_oui_download_test_unreachablePath());
		ob_end_clean();

		$calls    = $GLOBALS['__test_db_calls'];
		$vendor   = null;
		$last_sql = null;

		foreach ($calls as $i => $call) {
			if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT IGNORE INTO mac_track_oui_database') !== false) {
				$vendor = $i;
				expect($call['params'])->toBe(['525400', 'Virtual/KVM Host', '']);
			}

			if ($call['fn'] === 'db_execute' && strpos($call['sql'], 'mac_track_oui_database') !== false) {
				$last_sql = $i;
			}
		}

		expect($vendor)->not->toBeNull();
		expect($vendor)->toBeGreaterThan($last_sql);
	})->with(wm_test_mactrack_oui_download_test_importKinds());

it('known vendors keep arecord the table already holds', function () {
		expect(MACTRACK_KNOWN_VENDOR_MACS)->toBe(['525400' => 'Virtual/KVM Host']);

		mactrack_ensure_known_vendor_macs();

		$calls = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($c) => $c['fn'] === 'db_execute_prepared'));

		expect($calls)->toHaveCount(1);
		expect($calls[0]['sql'])->toContain('INSERT IGNORE INTO mac_track_oui_database');
	});

it('parses vendor records', function () {
		$records = mactrack_parse_oui_database(file(wm_test_mactrack_oui_download_test_ouiFixture($this->tempFiles)));

		expect($records)->toBe([[
			'vendor_mac'     => 'AABBCC',
			'vendor_name'    => 'Example Vendor Inc.',
			'vendor_address' => 'Example Vendor Inc., 123 Example Street',
		]]);
	});

it('partial fallback list keeps existing vendors', function () {
		ob_start();
		import_oui_database('ui', wm_test_mactrack_oui_download_test_unreachablePath(), wm_test_mactrack_oui_download_test_ouiFixture($this->tempFiles));
		$output = ob_get_clean();

		expect($output)->toContain('OUI Database Download from IEEE Complete');
		expect(wm_test_mactrack_oui_download_test_executedSql())->not->toContain('UPDATE mac_track_oui_database SET present=0');

		$replaced = false;

		foreach (wm_test_mactrack_oui_download_test_executedSql() as $sql) {
			if (strpos($sql, 'REPLACE INTO mac_track_oui_database') !== false) {
				$replaced = true;
			}
		}

		expect($replaced)->toBeTrue();

		$notes = array_filter(wm_test_mactrack_oui_download_test_loggedMessages(), static function ($message): bool {
			return strpos($message, 'partial fallback list') !== false;
		});

		expect($notes)->toHaveCount(1);
	});

it('parser strips aleading comma', function () {
		$records = mactrack_parse_oui_database([
			"AA-BB-CC   (hex)\t\t,Leading Comma Ltd\n",
			"AABBCC     (base 16)\t\t,Main Street\n",
			"\n",
		]);

		expect($records[0]['vendor_name'])->toBe('Leading Comma Ltd');
		expect($records[0]['vendor_address'])->toBe('Main Street');
	});

it('parser flushes an unterminated final vendor once', function () {
		$lines = [
			"AA-BB-CC   (hex)\t\tExample Ltd\n",
			"AABBCC     (base 16)\t\tMain Street\n",
		];
		$records = mactrack_parse_oui_database($lines);
		expect($records)->toHaveCount(1);
		expect($records[0]['vendor_mac'])->toBe('AABBCC');
		expect($records[0]['vendor_address'])->toBe('Main Street');
		expect(mactrack_parse_oui_database(array_merge($lines, ["\n"])))->toBe($records);
		expect(mactrack_parse_oui_database([]))->toBe([]);
	});

it('download always has atimeout', function () {
		$options = mactrack_oui_stream_options('', 'user', 'secret');

		expect($options['http']['timeout'])->toBe(30);
		expect($options['http'])->not->toHaveKey('proxy');
		expect($options['http'])->not->toHaveKey('header');
	});

it('proxy without login sends no credentials', function () {
		$options = mactrack_oui_stream_options('tcp://proxy.example:3128', '', '');

		expect($options['http']['proxy'])->toBe('tcp://proxy.example:3128');
		expect($options['http'])->not->toHaveKey('header');
	});

it('proxy login keeps the proxy', function () {
		$options = mactrack_oui_stream_options('tcp://proxy.example:3128', 'user', 'secret');

		expect($options['http']['proxy'])->toBe('tcp://proxy.example:3128');
		expect($options['http']['method'])->toBe('GET');
		expect($options['http']['timeout'])->toBe(30);
		expect($options['http']['header'])->toBe('Proxy-Authorization: Basic ' . base64_encode('user:secret'));
	});
