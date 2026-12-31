<?php
/*
 * Update channel checks: the real Joomla backend searches for and installs updates from the lab update server.
 * Required by check.php, which provides the helpers.
 */

const SERVER   = 'https://updates.test';
const BETA     = SERVER . '/connector/beta.xml';
const STABLE   = SERVER . '/connector/stable.xml';
const PACKAGES = '/tmp/channel';
const RELEASES = 'github.com /pnptc-owner/pnptc-repo/releases/download';
const ASSETS   = 'release-assets.githubusercontent.com asset:';

/** Every TLS connection of the lab verifies against the system CA store; nothing here switches that off. */
function server(string $request): string
{
	$ch = curl_init(SERVER . $request);
	curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
	$body = curl_exec($ch);
	$body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200 || throw new RuntimeException('update server: ' . curl_error($ch));

	return $body;
}

function serve(string $set, string $mode = 'ok'): void
{
	server("/_control?set=$set&mode=$mode");
}

/** @return string[] "<host> <path> <status>" of the requests since the last serve(). */
function requests(): array
{
	return array_values(array_filter(explode("\n", server('/_log'))));
}

/** A request to the named feed was answered, and no other host and no other feed was asked. */
function asked(string $name, string $feed): void
{
	$log   = requests();
	$feeds = array_values(array_unique(preg_grep('/\.xml /', $log)));
	check("$name: only $feed requested, answered 200", $feeds === ["updates.test /connector/$feed 200"]
		&& preg_grep('/^(?!updates\.test )/', $log) === [], implode('; ', $log));
}

/** @return array{status:int,body:string} One request of the backend session. */
function backend(string $query, ?array $post = null): array
{
	static $ch;

	if ($ch === null)
	{
		$ch = curl_init();
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT => 180]);
	}

	curl_setopt($ch, CURLOPT_URL, HOST . '/administrator/index.php' . $query);
	$post === null
		? curl_setopt($ch, CURLOPT_HTTPGET, true)
		: curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
	$body = (string) curl_exec($ch);

	return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body];
}

function formToken(string $html): string
{
	preg_match('/<input type="hidden" name="([a-f0-9]{32})" value="1"/', $html, $m)
	|| preg_match('/"csrf\.token":"([a-f0-9]{32})"/', $html, $m)
	|| throw new RuntimeException('no form token in the backend page');

	return $m[1];
}

function login(): void
{
	$page = backend('')['body'];
	preg_match('/name="return" value="([^"]*)"/', $page, $return);
	$page = backend('', ['username' => 'admin', 'passwd' => getenv('ADMIN_PASS'), 'option' => 'com_login', 'task' => 'login',
		'return' => $return[1] ?? '', formToken($page) => 1])['body'];
	check('backend login', str_contains($page, 'task=logout'));
}

/** The messages of a backend page as "type: text" lines. */
function messages(string $html): string
{
	preg_match_all('#<div class="alert alert-(\w+)">(.*?)</div>#s', $html, $m, PREG_SET_ORDER);

	return implode(' | ', array_map(
		fn($x) => $x[1] . ': ' . trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($x[2]), ENT_QUOTES))), $m
	));
}

function packageId(): int
{
	return (int) value("SELECT extension_id FROM #__extensions WHERE type = 'package' AND element = 'pkg_panopticon'");
}

/** The button "Find Updates" of System, Update, Extensions. */
function find(): array
{
	$page = backend('?option=com_installer&view=update');
	$page = backend('?option=com_installer&view=update', ['task' => 'update.find', formToken($page['body']) => 1]);
	$eid  = packageId();
	$rows = sql("SELECT update_id, version, infourl FROM #__updates WHERE extension_id = $eid");

	return ['status' => $page['status'], 'html' => $page['body'], 'rows' => $rows, 'messages' => messages($page['body'])];
}

function offers(string $name, array $found, ?string $version): void
{
	$versions = array_column($found['rows'], 'version');
	check("$name: " . ($version === null ? 'nothing offered' : "offers $version"),
		$found['status'] === 200 && $versions === ($version === null ? [] : [$version]),
		'offered=' . (implode(',', $versions) ?: 'none') . ' HTTP ' . $found['status']);

	if ($version === null || count($found['rows']) !== 1)
	{
		return;
	}

	$id = $found['rows'][0]['update_id'];
	preg_match_all('#<tr\b.*?</tr>#s', $found['html'], $trs);
	$row = array_values(preg_grep('#name="cid\[\]" value="' . $id . '"#', $trs[0]))[0] ?? '';
	check("$name: the update list shows the row without an info URL",
		$found['rows'][0]['infourl'] === '' && str_contains($row, $version) && str_contains($row, 'Custosio Connect')
		&& !str_contains($row, 'target="_blank"'),
		'infourl=' . var_export($found['rows'][0]['infourl'], true) . ', row ' . ($row === '' ? 'missing' : 'shown'));
}

/** The button "Update" for the one offered row. */
function update(array $found): string
{
	$page = backend('?option=com_installer&view=update', [
		'task' => 'update.update', 'cid' => [$found['rows'][0]['update_id'] ?? 0], 'boxchecked' => 1, formToken($found['html']) => 1,
	]);

	return "HTTP {$page['status']} " . messages($page['body']);
}

/** Every update site which belongs to the connector or points to its old or new hosts. */
function sites(): array
{
	$rows = sql("SELECT s.location, s.enabled, GROUP_CONCAT(e.element ORDER BY e.element) AS linked FROM #__update_sites s "
		. 'LEFT JOIN #__update_sites_extensions m ON m.update_site_id = s.update_site_id '
		. 'LEFT JOIN #__extensions e ON e.extension_id = m.extension_id '
		. "WHERE s.location LIKE '%panopticon%' OR s.location LIKE '%akeeba%' OR s.location LIKE '%updates.test%' "
		. "OR s.name LIKE '%Panopticon%' OR s.name LIKE '%Custosio%' OR e.element LIKE '%panopticon%' GROUP BY s.update_site_id ORDER BY s.update_site_id");

	return array_map(fn($r) => $r['location'] . ' enabled=' . $r['enabled'] . ' linked=' . ($r['linked'] ?? '-'), $rows);
}

function oneSite(string $name, string $location, int $enabled = 1): void
{
	$have = sites();
	check("$name: exactly one update site, " . basename($location) . ", enabled=$enabled",
		$have === ["$location enabled=$enabled linked=pkg_panopticon"], implode('; ', $have) ?: 'none');
}

/** Version of every part of the connector, data and token kept, API answering. */
function installed(string $name, string $version, string $token): void
{
	$versions = [];

	foreach (sql("SELECT type, folder, element, enabled, manifest_cache FROM #__extensions WHERE element LIKE '%panopticon%'") as $row)
	{
		$versions[trim($row['type'] . ':' . $row['folder'], ':')] = json_decode($row['manifest_cache'], true)['version']
			. ($row['enabled'] ? '' : ' disabled');
	}

	ksort($versions);
	$expected = array_fill_keys(['component', 'package', 'plugin:console', 'plugin:system', 'plugin:webservices'], $version);
	$file     = (string) @file_get_contents(ROOT . '/administrator/components/com_panopticon/version.php');
	check("$name: all five extensions are $version and enabled", $versions === $expected && str_contains($file, "'$version'"),
		json_encode($versions));

	$api  = http('GET', 'v1/panopticon/extensions?page[limit]=10000', $token);
	$core = http('GET', 'v1/panopticon/core/update', $token);
	$got  = $core['json']['data']['attributes']['panopticon']['version'] ?? null;
	check("$name: token and API work", $api['status'] === 200 && $core['status'] === 200 && $got === $version,
		"extensions HTTP {$api['status']}, core/update HTTP {$core['status']}, reported " . var_export($got, true));
}

/** Which extensions exist. An upgrade keeps every row; a second installation would add one. */
function identity(): array
{
	return [
		sql("SELECT extension_id, type, folder, element, enabled FROM #__extensions WHERE element LIKE '%panopticon%' "
			. "OR element LIKE '%custosio%' ORDER BY extension_id"),
		value('SELECT COUNT(*) FROM #__extensions'),
	];
}

/** Everything an update which fails must leave alone. */
function state(): array
{
	$files = [];
	$roots = array_merge(
		glob(ROOT . '/{,administrator/,api/}components/com_panopticon', GLOB_BRACE),
		glob(ROOT . '/plugins/*/panopticon'),
		glob(ROOT . '/{,administrator/}language/*/*panopticon*', GLOB_BRACE),
		glob(ROOT . '/administrator/manifests/{packages,packages/panopticon}/*panopticon*', GLOB_BRACE)
	);

	foreach ($roots as $root)
	{
		foreach (is_file($root) ? [$root] : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file)
		{
			$files[(string) $file] = hash_file('sha256', (string) $file);
		}
	}

	ksort($files);

	return [
		'files'      => $files,
		'extensions' => sql("SELECT element, type, folder, enabled, params, manifest_cache FROM #__extensions WHERE element LIKE '%panopticon%' ORDER BY extension_id"),
		'sites'      => sites(),
		'data'       => data(),
	];
}

/** What the connector owns in the database. */
function data(): array
{
	return [
		value("SELECT COUNT(*) FROM #__panopticon_coresums WHERE path = 'pnptc-keep'"),
		value("SELECT params FROM #__extensions WHERE element = 'com_panopticon' AND type = 'component'"),
		value("SELECT profile_value FROM #__user_profiles WHERE profile_key = 'joomlatoken.token' AND user_id = "
			. "(SELECT id FROM #__users WHERE username = 'admin')"),
	];
}

function sameInstallation(string $name, array $before, string $token): void
{
	$after = identity();
	check("$name: the same five extensions, no second installation", count($before[0]) === 5 && $after === $before,
		json_encode([$before, $after]));
	displayNames($name, $token);
}

function mark(): void
{
	sql("INSERT INTO #__panopticon_coresums (path, checksum) VALUES ('pnptc-keep', 'marker')");
	sql("UPDATE #__extensions SET params = '{\"sysinfo\":\"0\",\"allow_remote_install\":\"1\"}' WHERE element = 'com_panopticon' AND type = 'component'");
}

function tmpEntries(): array
{
	return array_values(array_diff(scandir(tmpPath()), ['.', '..', 'index.html']));
}

/**
 * The command line cannot invalidate the opcode cache of the web server, which looks at changed files only every two
 * seconds. A request inside that window may still run with the previous class map.
 */
function settle(): void
{
	sleep(3);
}

/** Removes downloaded and unpacked packages, so that whatever an update leaves behind shows as new. */
function clearPackages(): void
{
	foreach (preg_grep('/\.zip$|^install_/', tmpEntries()) as $entry)
	{
		$path = tmpPath() . "/$entry";

		if (is_dir($path))
		{
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::CHILD_FIRST) as $file)
			{
				$file->isDir() ? rmdir((string) $file) : unlink((string) $file);
			}

			rmdir($path);
		}
		else
		{
			unlink($path);
		}
	}
}

/** Installation by hand, as with "Upload Package File". */
function byHand(string $name, string $zip): void
{
	[$code, $output] = cli('extension:install', '--path=' . PACKAGES . "/$zip", '--no-interaction');
	check("$name: installed by hand", $code === 0, "exit $code" . ($code ? " $output" : ''));
	settle();
}

function byServer(string $name, string $set, string $version, string $token): void
{
	serve($set);
	$found = find();
	asked("$name find", 'beta.xml');
	offers($name, $found, $version);
	$before   = data();
	$messages = update($found);
	check("$name: Joomla reports success", str_contains($messages, 'success: Updating package was successful.')
		&& !str_contains($messages, 'danger:') && !str_contains($messages, 'checksum'), $messages);
	$downloads = array_values(preg_grep('/\.zip /', requests()));
	$wanted    = [RELEASES . "/v$version/pkg_panopticon-$version.zip 302", ASSETS . "pkg_panopticon-$version.zip 200"];
	check("$name: package downloaded from the release, over the redirect to the asset host",
		array_values(array_unique($downloads)) === $wanted, implode('; ', requests()));
	check("$name: data and token kept", data() === $before);
	installed($name, $version, $token);
}

function failedUpdate(string $name, string $mode, string $expected): void
{
	serve('beta2', $mode);
	$found = find();
	offers($name, $found, '1.3.0-beta.2');
	clearPackages();
	$before   = state();
	$left     = tmpEntries();
	check("$name: no package in the temporary directory before", preg_grep('/\.zip$|^install_/', $left) === [], implode(' ', $left));
	$messages = update($found);
	$log      = requests();
	check("$name: Joomla reports the failure", str_contains($messages, $expected) && !str_contains($messages, 'was successful'), $messages);
	check("$name: the package was requested",
		in_array(ASSETS . 'pkg_panopticon-1.3.0-beta.2.zip 200' . ($mode === 'truncate' ? ' truncated' : ''), $log, true),
		implode('; ', $log));
	$after   = state();
	$changed = array_keys(array_filter($before, fn($v, $k) => $after[$k] !== $v, ARRAY_FILTER_USE_BOTH));
	check("$name: site unchanged (files, extensions, update sites, data)", $changed === [] && count($before['files']) > 20,
		$changed ? 'changed: ' . implode(',', $changed) : count($before['files']) . ' files compared');
	$new = array_values(array_diff(tmpEntries(), $left));
	report('INFO', "$name: left in the temporary directory", implode(' ', $new) ?: 'nothing');

	if ($mode === 'truncate')
	{
		check("$name: no partial package left", preg_grep('/\.zip$/', $new) === []);
	}
}

function remove(string $name): void
{
	[$code] = cli('extension:remove', (string) packageId(), '--no-interaction');
	settle();
	check("$name: uninstalled, no update site left", $code === 0 && packageId() === 0 && sites() === [],
		"exit $code " . implode('; ', sites()));
}

function channel(): void
{
	check('lab: the update server has a certificate the site trusts', server('/_log') !== null);
	login();

	// 1.2.2 to beta1 by hand
	$name = '1.2.2 to beta1';
	byHand('upstream 1.2.2', 'pkg_panopticon-1.2.2.zip');
	$token = trim(cli('panopticon:token:get', '-u', 'admin', '--no-ansi', '-q')[1]);
	$page = backend('?option=com_panopticon')['body'];
	check('upstream 1.2.2: the component page shows the original name', str_contains($page, 'Akeeba Panopticon Connector'));
	check('upstream 1.2.2: upstream update site recorded', sites() === [LEGACY_CDN . ' enabled=1 linked=pkg_panopticon'],
		implode('; ', sites()));
	mark();
	$before = data();
	$parts  = identity();
	serve('beta1');
	byHand($name, 'pkg_panopticon-1.3.0-beta.1.zip');
	check("$name: data and token kept", data() === $before);
	sameInstallation($name, $parts, $token);
	oneSite($name, BETA);
	installed($name, '1.3.0-beta.1', $token);
	$page = backend('?option=com_panopticon')['body'];
	check("$name: the component page shows the new name only",
		str_contains($page, 'Custosio Connect') && !str_contains($page, 'Akeeba Panopticon'));
	serve('beta1');
	$found = find();
	asked("$name: same version", 'beta.xml');
	offers("$name: same version", $found, null);

	// Failures, then the retry
	failedUpdate('tampered package', 'tamper', 'danger: The checksum verification failed.');
	failedUpdate('aborted download', 'truncate', 'Failed to download package.');
	byServer('beta1 to beta2', 'beta2', '1.3.0-beta.2', $token);
	oneSite('beta1 to beta2', BETA);

	serve('beta1');
	$found = find();
	asked('older version in the feed', 'beta.xml');
	offers('older version in the feed', $found, null);

	byServer('beta2 to 1.3.0', 'stable', '1.3.0', $token);
	oneSite('beta2 to 1.3.0', STABLE);

	serve('next');
	$found = find();
	asked('stable installation, newer beta published', 'stable.xml');
	offers('stable installation, newer beta published', $found, null);
	remove('chain A');

	// Control for the check above: a beta installation is offered that newer beta.
	byHand('control', 'pkg_panopticon-1.3.0-beta.2.zip');
	serve('next');
	$found = find();
	asked('control', 'beta.xml');
	offers('control: beta installation, same feeds', $found, '1.3.1-beta.1');
	remove('control');

	// fork.6 to beta1 by hand
	$name = 'fork.6 to beta1';
	byHand('fork.6', 'pkg_panopticon-1.2.3-fork.6.zip');
	check('fork.6: no update site', sites() === [], implode('; ', sites()));
	mark();
	$before = data();
	$parts  = identity();
	serve('beta1');
	byHand($name, 'pkg_panopticon-1.3.0-beta.1.zip');
	check("$name: data and token kept", data() === $before);
	sameInstallation($name, $parts, $token);
	oneSite($name, BETA);
	installed($name, '1.3.0-beta.1', $token);

	// A disabled update site
	sql("UPDATE #__update_sites SET enabled = 0 WHERE location = '" . BETA . "'");
	serve('beta2');
	$found = find();
	offers('disabled update site', $found, null);
	check('disabled update site: no feed requested', requests() === [], implode('; ', requests()));
	report('INFO', 'disabled update site: Joomla shows', $found['messages']);
	installed('disabled update site', '1.3.0-beta.1', $token);
	oneSite('disabled update site, after API requests', BETA, 0);
	byHand('disabled update site, beta2 by hand', 'pkg_panopticon-1.3.0-beta.2.zip');
	oneSite('disabled update site, beta2 by hand', BETA, 0);
	byHand('disabled update site, 1.3.0 by hand', 'pkg_panopticon-1.3.0.zip');
	oneSite('disabled update site, 1.3.0 by hand', STABLE, 0);
	remove('chain B');
}
