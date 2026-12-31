<?php
/*
 * Black-box checks against a disposable Joomla site. Run inside the web container by run.sh, never anywhere else.
 *
 * Output: one "PASS|FAIL|BLOCKED|NOT_RUN <check> <detail>" line per check. Exit code 1 if anything failed.
 */

use Akeeba\Panopticon\Tests\Integration\RouteCatalogue;
use Akeeba\Panopticon\Tests\Integration\SiteFixtures;

require '/app/tests/integration/src/SiteFixtures.php';
require '/app/tests/integration/src/RouteCatalogue.php';
require __DIR__ . '/core-download.php';
require __DIR__ . '/core-origin.php';
require __DIR__ . '/fetches.php';

const ROOT = '/var/www/html';
const HOST = 'http://127.0.0.1';

$failures = 0;

function report(string $status, string $check, string $detail = ''): void
{
	global $failures;

	$failures += $status === 'FAIL' ? 1 : 0;
	echo rtrim(sprintf('%-7s %s %s', $status, $check, $detail)), PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): bool
{
	report($ok ? 'PASS' : 'FAIL', $name, $detail);

	return $ok;
}

function sql(string $query): array
{
	static $db;

	$db     ??= new mysqli('db', 'root', getenv('JTEST_DB_PASSWORD'), 'joomla');
	$result = $db->query(str_replace('#__', 'jtest_', $query));

	if ($result === false)
	{
		throw new RuntimeException($db->error);
	}

	return $result === true ? [] : $result->fetch_all(MYSQLI_ASSOC);
}

function value(string $query)
{
	$rows = sql($query);

	return $rows ? reset($rows[0]) : null;
}

function cli(string ...$arguments): array
{
	return SiteFixtures::cli($arguments);
}

/** @return array{status:int,raw:string,json:mixed} */
function http(string $method, string $path, ?string $token = null, $body = null, string $type = ''): array
{
	$headers = ['Accept: application/vnd.api+json', 'User-Agent: panopticon/2.6.0'];

	if ($token !== null)
	{
		$headers[] = 'Authorization: Bearer ' . $token;
		$headers[] = 'X-Joomla-Token: ' . $token;
	}

	if (is_array($body))
	{
		$body = http_build_query($body);
		$type = 'application/x-www-form-urlencoded';
	}

	if ($type !== '')
	{
		$headers[] = 'Content-Type: ' . $type;
	}

	$ch = curl_init(HOST . '/api/index.php/' . $path);
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
		CURLOPT_TIMEOUT        => 120,
	] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]));
	$raw = curl_exec($ch);

	return [
		'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
		'raw'    => (string) $raw,
		'json'   => json_decode((string) $raw, true),
	];
}

function brief(array $response): string
{
	return 'HTTP ' . $response['status'] . ' ' . substr(preg_replace('/\s+/', ' ', $response['raw']), 0, 220);
}

/** Require a 2xx response whose attributes contain every key the central server reads. */
function fields(string $name, array $response, ?array $attributes, array $keys): void
{
	$missing = $attributes === null ? $keys : array_values(array_diff($keys, array_keys($attributes)));
	$ok      = $response['status'] >= 200 && $response['status'] < 300 && $missing === [];

	check($name, $ok, $ok ? 'HTTP ' . $response['status'] : 'missing: ' . implode(',', $missing) . ' | ' . brief($response));
}

function zip(string $file, array $entries): void
{
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);

	foreach ($entries as $name => $content)
	{
		$zip->addFromString($name, $content);
	}

	$zip->close();
}

/** A disposable, never enabled system plugin with a local update server. */
function dummyPlugin(string $element, string $version): void
{
	zip(ROOT . "/pnptc/$element-$version.zip", [
		"$element.xml" => '<?xml version="1.0"?><extension type="plugin" group="system" method="upgrade">'
			. "<name>plg_system_$element</name><version>$version</version>"
			. "<files><filename plugin=\"$element\">$element.php</filename></files><dlid prefix=\"dlid=\"/>"
			. '<updateservers><server type="extension">' . HOST . "/pnptc/$element.xml</server></updateservers></extension>",
		"$element.php" => "<?php defined('_JEXEC') || die;",
	]);
}

function updateFeed(string $element, string $version): void
{
	file_put_contents(
		ROOT . "/pnptc/$element.xml",
		"<?xml version=\"1.0\"?><updates><update><name>$element</name><element>$element</element><type>plugin</type>"
		. "<folder>system</folder><client>site</client><version>$version</version><downloads>"
		. '<downloadurl type="full" format="zip">' . HOST . "/pnptc/$element-$version.zip</downloadurl></downloads>"
		. '<targetplatform name="joomla" version="[456]\..*"/></update></updates>'
	);
}

/** State which a rejected request must not change. */
function snapshot(): string
{
	return md5(json_encode([
		sql('SELECT element, type, folder, enabled, params, manifest_cache FROM #__extensions ORDER BY extension_id'),
		sql('SELECT location, enabled, extra_query FROM #__update_sites ORDER BY update_site_id'),
		sql('SELECT COUNT(*) FROM #__panopticon_coresums'),
		sql('SELECT COUNT(*) FROM #__users'),
		is_file(ROOT . '/administrator/components/com_joomlaupdate/update.php'),
	]));
}

function routes(): array
{
	$parameters = [':id' => '999999', ':element' => 'pkg_panopticon', ':step' => '0'];
	$list       = [];

	foreach (RouteCatalogue::routes() as $route)
	{
		foreach ($route->methods as $method)
		{
			$list[] = [$method, strtr($route->pattern, $parameters)];
		}
	}

	return $list;
}

function rejectionMatrix(string $case, ?string $token, array $expected): void
{
	$bad = [];

	foreach (routes() as [$method, $path])
	{
		$response = http($method, $path, $token);

		if (!in_array($response['status'], $expected, true))
		{
			$bad[] = "$method $path=" . $response['status'];
		}
	}

	check(
		"J-01 reject[$case]", $bad === [],
		count(routes()) . ' routes, expected ' . implode('/', $expected) . ($bad ? ', got: ' . implode('; ', $bad) : '')
	);
}

function installation(): void
{
	[$code, $output] = cli('extension:install', '--path=/tmp/connector.zip', '--no-interaction');
	check('J-03 install', $code === 0, "exit $code" . ($code ? " $output" : ''));

	$rows = sql("SELECT type, folder, element, enabled FROM #__extensions WHERE element IN ('pkg_panopticon','com_panopticon') OR element = 'panopticon'");
	$have = [];

	foreach ($rows as $row)
	{
		$have[] = trim($row['type'] . ':' . $row['folder'], ':') . '=' . $row['enabled'];
	}

	sort($have);
	check(
		'J-03 extensions-enabled',
		$have === ['component=1', 'package=1', 'plugin:console=1', 'plugin:system=1', 'plugin:webservices=1'],
		implode(' ', $have)
	);

	$files = [
		'administrator/components/com_panopticon/version.php', 'api/components/com_panopticon/src/Dispatcher/Dispatcher.php',
		'plugins/webservices/panopticon/panopticon.xml', 'plugins/system/panopticon/panopticon.xml',
		'plugins/console/panopticon/panopticon.xml',
	];
	$missing = array_filter($files, fn($f) => !is_file(ROOT . '/' . $f));
	check('J-03 files', $missing === [], implode(' ', $missing));
	check('J-03 table', sql("SHOW TABLES LIKE 'jtest_panopticon_coresums'") !== []);

	$sites = array_column(sql("SELECT location FROM #__update_sites WHERE location LIKE '%panopticon%' "
		. "OR location LIKE '%updates.test%' OR name LIKE '%Panopticon%' OR name LIKE '%Custosio%'"), 'location');
	check('J-03 recorded update site matches the version', $sites === array_values(array_filter([getenv('PNPTC_SITE')])),
		implode(' ', $sites) ?: 'none');
}

function authorisation(string $admin): void
{
	$source = file_get_contents('/app/plugins/webservices/panopticon/src/Extension/Panopticon.php');
	$count  = substr_count($source, 'new Route(');
	check('J-01 route-catalogue', $count === count(routes()), "plugin declares $count, catalogue has " . count(routes()));

	// An ordinary account as Joomla creates it: not in a token group, no API login. Must precede the fixtures below.
	cli('user:add', '--username=plain', '--name=Plain', '--password=' . SiteFixtures::PASSWORD, '--email=plain@example.com',
		'--usergroup=Registered', '--no-interaction');
	$secret = preg_match("#\\\$secret\s*=\s*'([^']+)'#", file_get_contents(ROOT . '/configuration.php'), $m) ? $m[1] : '';
	$seed   = random_bytes(32);
	$id     = (int) value("SELECT id FROM #__users WHERE username = 'plain'");
	sql("INSERT INTO #__user_profiles (user_id, profile_key, profile_value, ordering) VALUES ($id, 'joomlatoken.token', '"
		. base64_encode($seed) . "', 1), ($id, 'joomlatoken.enabled', '1', 2)");
	$plain = base64_encode("sha256:$id:" . hash_hmac('sha256', $seed, $secret));
	check('J-01 plain-user-exists', $id > 0 && $secret !== '');

	$personas = [];

	foreach ([SiteFixtures::MINIMAL, SiteFixtures::POWERFUL] as $persona)
	{
		$personas[$persona] = SiteFixtures::persona($persona)['token'];
	}

	$before = snapshot();
	$decoded  = explode(':', base64_decode($admin));
	$tampered = base64_encode($decoded[0] . ':' . $decoded[1] . ':' . strrev($decoded[2]));

	rejectionMatrix('anonymous', null, [401]);
	rejectionMatrix('garbage-token', 'not-a-token', [401]);
	rejectionMatrix('tampered-superuser-token', $tampered, [401]);
	rejectionMatrix('plain-user-default', $plain, [401, 403]);

	$adminId = (int) value("SELECT id FROM #__users WHERE username = 'admin'");
	sql("UPDATE #__user_profiles SET profile_value = '0' WHERE user_id = $adminId AND profile_key = 'joomlatoken.enabled'");
	rejectionMatrix('revoked-superuser-token', $admin, [401]);
	sql("UPDATE #__user_profiles SET profile_value = '1' WHERE user_id = $adminId AND profile_key = 'joomlatoken.enabled'");

	foreach ($personas as $persona => $token)
	{
		$probe = http('GET', 'v1/content/articles', $token);
		check("J-01 positive-control[$persona]", $probe['status'] === 200, 'core API HTTP ' . $probe['status']);
		rejectionMatrix("$persona-not-superuser", $token, [403]);
	}

	check('J-01 rejected-requests-had-no-effect', snapshot() === $before);
}

/** The translated names of the five parts of the connector, as the site lists its extensions. */
function displayNames(string $label, string $token): void
{
	// The route of the connector leaves out the parts of a package, the core route lists all of them.
	$response = http('GET', 'v1/extensions?page[limit]=2000', $token);
	$names    = preg_grep('/panopticon|custosio/i',
		array_column(array_column($response['json']['data'] ?? [], 'attributes'), 'name'));

	sort($names);
	$expected = [
		'Console - Custosio Connect', 'Custosio Connect', 'Custosio Connect',
		'System - Custosio Connect Troubleshooting Aid', 'Web Services - Custosio Connect',
	];
	check("$label: display names", $names === $expected, implode(' | ', $names));
}

function reading(string $admin): void
{
	$response = http('GET', 'v1/panopticon/extensions?page[limit]=10000', $admin);
	$items    = array_column($response['json']['data'] ?? [], 'attributes');
	$package  = array_values(array_filter($items, fn($i) => ($i['element'] ?? '') === 'pkg_panopticon'))[0] ?? null;
	fields('J-02 GET extensions', $response, $package, [
		'extension_id', 'name', 'description', 'type', 'element', 'folder', 'client_id', 'type_translated',
		'folder_translated', 'client_translated', 'enabled', 'protected', 'locked', 'version', 'new_version', 'security',
		'author', 'authorUrl', 'authorEmail', 'updatesites', 'downloadkey', 'naughtyUpdates',
	]);

	$response = http('GET', 'v1/extensions?page[limit]=2000', $admin);
	$ours     = array_filter(array_column($response['json']['data'] ?? [], 'attributes'),
		fn($i) => preg_match('/Panopticon|Custosio/i', $i['name'] ?? '') === 1);
	$enabled  = array_filter($ours, fn($i) => ($i['status'] ?? null) == 1 || ($i['enabled'] ?? null) == 1);
	check('J-02 onboarding core v1/extensions', $ours !== [] && count($ours) === count($enabled),
		count($enabled) . '/' . count($ours) . ' entries of the connector enabled, HTTP ' . $response['status']);
	displayNames('J-02', $admin);

	$response   = http('GET', 'v1/panopticon/core/update?force=1', $admin);
	$attributes = $response['json']['data']['attributes'] ?? null;
	fields('J-02 GET core/update', $response, $attributes, [
		'current', 'currentStability', 'latest', 'latestStability', 'phpVersion', 'extensionAvailable',
		'updateSiteAvailable', 'maxCacheHours', 'minimumStability', 'lastUpdateTimestamp', 'overridesChanged',
		'panopticon', 'admintools', 'serverInfo',
	]);
	check('J-02 core/update panopticon.api', ($attributes['panopticon']['api'] ?? 0) >= 101,
		'version ' . ($attributes['panopticon']['version'] ?? '?') . ' api ' . ($attributes['panopticon']['api'] ?? '?'));

	// Template override fixture
	@mkdir(ROOT . '/templates/cassiopeia/html/mod_login', 0755, true);
	file_put_contents(ROOT . '/templates/cassiopeia/html/mod_login/default.php',
		file_get_contents(ROOT . '/modules/mod_login/tmpl/default.php') . "\n<?php // changed\n");
	sql("INSERT INTO #__template_overrides (template, hash_id, extension_id, state, action, client_id, created_date, modified_date) "
		. "VALUES ('cassiopeia', '" . base64_encode('/html/mod_login/default.php') . "', "
		. (int) value("SELECT extension_id FROM #__extensions WHERE type = 'template' AND element = 'cassiopeia'") . ", 0, 'Joomla Update', 0, NOW(), NOW())");
	$override = (int) value('SELECT MAX(id) FROM #__template_overrides');

	$response = http('GET', 'v1/panopticon/template/overrides/changed?page[limit]=20&page[offset]=0', $admin);
	fields('J-02 GET template/overrides/changed', $response, $response['json']['data'][0]['attributes'] ?? null,
		['template', 'hash_id', 'client_id', 'action', 'created_date', 'modified_date']);
	$response = http('GET', "v1/panopticon/template/overrides/changed/$override", $admin);
	fields('J-02 GET template/overrides/changed/:id', $response, $response['json']['data']['attributes'] ?? null,
		['coreSource', 'overrideSource']);

	foreach (['updatesites' => 'GET updatesites', 'akeebabackup/info' => 'GET akeebabackup/info (not installed)'] as $path => $name)
	{
		$response = http('GET', "v1/panopticon/$path", $admin);
		check("J-02 $name", $response['status'] === 200 && isset($response['json']['data']), brief($response));
	}

	// Admin Tools is not installed: only the negative behaviour can be observed.
	foreach (['GET admintools/scans', 'POST admintools/unblock', 'POST admintools/scanner/start'] as $route)
	{
		[$method, $path] = explode(' ', $route);
		$response = http($method, "v1/panopticon/$path", $admin);
		check("J-02 $route (not installed) is refused", $response['status'] >= 400, brief($response));
	}

	report('NOT_RUN', 'J-02 akeebabackup/admintools-positive', 'licensed packages not available');
}

function writing(string $admin): void
{
	@mkdir(ROOT . '/pnptc', 0755, true);
	dummyPlugin('pnptcurl', '1.0.0');
	dummyPlugin('pnptcurl', '2.0.0');
	dummyPlugin('pnptcput', '1.0.0');
	updateFeed('pnptcurl', '1.0.0');
	updateFeed('pnptcput', '1.0.0');

	$response = http('POST', 'v1/panopticon/extension/install', $admin, ['url' => HOST . '/pnptc/pnptcurl-1.0.0.zip']);
	fields('J-02 POST extension/install', $response, $response['json']['data']['attributes'] ?? null, ['status', 'messages']);
	check('J-02 POST extension/install effect', value("SELECT COUNT(*) FROM #__extensions WHERE element = 'pnptcurl'") == 1);

	$response = http('PUT', 'v1/panopticon/extension/install?filename=pnptcput.zip', $admin,
		file_get_contents(ROOT . '/pnptc/pnptcput-1.0.0.zip'), 'application/octet-stream');
	fields('J-02 PUT extension/install', $response, $response['json']['data']['attributes'] ?? null, ['status', 'messages']);
	check('J-02 PUT extension/install effect', value("SELECT COUNT(*) FROM #__extensions WHERE element = 'pnptcput'") == 1);

	updateFeed('pnptcurl', '2.0.0');
	$response = http('POST', 'v1/panopticon/updates?force=1', $admin);
	check('J-02 POST updates', $response['status'] === 204, brief($response));

	$eid      = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pnptcurl'");
	$response = http('GET', 'v1/panopticon/extensions?page[limit]=10000', $admin);
	$items    = array_column(array_column($response['json']['data'] ?? [], 'attributes'), null, 'extension_id');
	check('J-02 extension update detected', ($items[$eid]['new_version'] ?? null) === '2.0.0',
		'new_version=' . var_export($items[$eid]['new_version'] ?? null, true));

	$response = http('POST', 'v1/panopticon/update', $admin, ['eid' => [$eid]]);
	fields('J-02 POST update', $response, $response['json']['data'][0]['attributes'] ?? null, ['status', 'messages']);
	$manifest = json_decode((string) value("SELECT manifest_cache FROM #__extensions WHERE extension_id = $eid"), true);
	check('ENV extension update applied (test plugin)', ($manifest['version'] ?? null) === '2.0.0', 'version ' . ($manifest['version'] ?? '?'));

	$siteId   = (int) value("SELECT update_site_id FROM #__update_sites WHERE location LIKE '%/pnptc/pnptcurl.xml'");
	$response = http('PATCH', "v1/panopticon/updatesite/$siteId", $admin, json_encode(['extra_query' => 'pnptckey']),
		'application/json');
	$stored   = value("SELECT extra_query FROM #__update_sites WHERE update_site_id = $siteId");
	check('J-02 PATCH updatesite/:id', $response['status'] === 200
		&& ($response['json']['data']['attributes']['extra_query'] ?? null) === 'pnptckey' && $stored === 'dlid=pnptckey',
		'HTTP ' . $response['status'] . ' returned=' . var_export($response['json']['data']['attributes']['extra_query'] ?? null, true)
		. ' stored=' . var_export($stored, true));

	$response = http('POST', 'v1/panopticon/updatesites/rebuild', $admin);
	check('J-02 POST updatesites/rebuild', $response['status'] < 300, brief($response));

	// Core update plumbing with a harmless local file instead of a Joomla package, which TUF would reject.
	coreSourceType('collection');
	zip(ROOT . '/pnptc/pnptc-dummy.zip', ['pnptc-marker.txt' => str_repeat('x', 4096)]);
	$post = ['url' => HOST . '/pnptc/pnptc-dummy.zip'];

	for ($i = 0; $i < 5; $i++)
	{
		$response   = http('POST', 'v1/panopticon/core/update/download/chunked', $admin, $post);
		$attributes = $response['json']['data']['attributes'] ?? null;

		if (empty($attributes) || !empty($attributes['done']) || !empty($attributes['error']))
		{
			break;
		}

		$post = array_intersect_key($attributes, array_flip(['url', 'size', 'offset', 'chunk_index']));
	}

	fields('J-02 POST core/update/download/chunked', $response, $attributes,
		['basename', 'url', 'size', 'offset', 'chunk_index', 'done', 'error']);
	check('J-02 chunked download completes (local file)', !empty($attributes['done']) && empty($attributes['error']),
		'error=' . var_export($attributes['error'] ?? null, true));

	$response   = http('POST', 'v1/panopticon/core/update/activate', $admin, ['basename' => 'pnptc-dummy.zip']);
	$attributes = $response['json']['data']['attributes'] ?? null;
	// Never print this response: it contains the extraction password.
	$ok = $response['status'] === 200 && !empty($attributes['password']) && ($attributes['file'] ?? '') === 'pnptc-dummy.zip'
		&& ($attributes['filesize'] ?? 0) > 0;
	check('J-02 POST core/update/activate', $ok, 'HTTP ' . $response['status'] . ' file=' . ($attributes['file'] ?? '?')
		. ' filesize=' . var_export($attributes['filesize'] ?? null, true));
	$extract = file_get_contents(HOST . '/administrator/components/com_joomlaupdate/extract.php', false,
		stream_context_create(['http' => ['ignore_errors' => true]]));
	check('J-02 extract.php reachable', str_contains($http_response_header[0] ?? '', '200'), $http_response_header[0] ?? '');

	$response = http('POST', 'v1/panopticon/core/update/disable', $admin);
	check('J-02 POST core/update/disable', $response['status'] === 200
		&& !is_file(ROOT . '/administrator/components/com_joomlaupdate/update.php'), 'HTTP ' . $response['status']);

	$response = http('POST', 'v1/panopticon/core/update/postupdate', $admin, ['basename' => 'pnptc-dummy.zip']);
	check('J-02 POST core/update/postupdate (same version)', $response['status'] < 300, brief($response));

	$response = http('POST', 'v1/panopticon/core/update', $admin);
	check('J-02 POST core/update', $response['status'] === 200, brief($response));
	coreSourceType('tuf');

	// Checksums from a local mock; the public fallback server is never contacted.
	$mock = ROOT . '/pnptc/joomla/' . preg_replace('/\s/', '', trim(joomlaVersion()));
	@mkdir($mock, 0755, true);
	$index = preg_replace('#[\n\r\t\s\v]+#ms', ' ', file_get_contents(ROOT . '/index.php'));
	file_put_contents("$mock/sha256_squash.json.gz",
		gzencode(json_encode(['index.php' => hash('sha256', $index), 'pnptc-absent.php' => str_repeat('0', 64)])));
	$response = http('GET', 'v1/panopticon/core/checksum/prepare?checksumsBaseUrl=' . urlencode(SUMS), $admin);
	check('J-02 GET core/checksum/prepare (mock)', $response['status'] === 200 && $response['json'] === true, brief($response));
	$response = http('GET', 'v1/panopticon/core/checksum/step/0', $admin);
	check('J-02 GET core/checksum/step/:step', ($response['json']['done'] ?? null) === true
		&& isset($response['json']['last_id']) && ($response['json']['invalidFiles'] ?? null) === ['pnptc-absent.php'], brief($response));

	report('BLOCKED', 'ENV core update (POST core/update/download, real upgrade)', 'needs Joomla update servers; internal network');
}

function joomlaVersion(): string
{
	[, $output] = cli('--version', '--no-ansi');

	return preg_match('/\d+\.\d+\.\d+/', $output, $m) ? $m[0] : '';
}

function reinstall(string $admin): void
{
	sql("INSERT INTO #__panopticon_coresums (path, checksum) VALUES ('pnptc-keep', 'marker')");
	sql("UPDATE #__extensions SET params = '{\"sysinfo\":\"0\",\"allow_remote_install\":\"1\"}' WHERE element = 'com_panopticon' AND type = 'component'");
	$state = fn() => [
		value("SELECT COUNT(*) FROM #__panopticon_coresums WHERE path = 'pnptc-keep'"),
		value("SELECT params FROM #__extensions WHERE element = 'com_panopticon' AND type = 'component'"),
		value("SELECT COUNT(*) FROM #__extensions WHERE element IN ('panopticon','com_panopticon','pkg_panopticon')"),
		value("SELECT COUNT(*) FROM #__update_sites WHERE location LIKE '%pkg_panopticon%' OR name LIKE '%Panopticon%' OR name LIKE '%Custosio%' OR location LIKE '%updates.test/connector/%'"),
	];
	$before = $state();

	[$code, $output] = cli('extension:install', '--path=/tmp/connector.zip', '--no-interaction');
	check('J-03 reinstall over existing', $code === 0, "exit $code" . ($code ? " $output" : ''));
	$after = $state();
	check('J-03 reinstall keeps data', $before === $after, $before === $after ? '' : json_encode([$before, $after]));
	check('J-03 token still valid after reinstall', http('GET', 'v1/panopticon/extensions', $admin)['status'] === 200);
}

/** A disposable system plugin which raises a PHP Error when a request carries the marker header. */
function boomPlugin(): void
{
	$provider = <<<'PHP'
<?php
defined('_JEXEC') || die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\CMS\Extension\PluginInterface;

return new class implements ServiceProviderInterface {
	public function register(Container $container)
	{
		$container->set(PluginInterface::class, function (Container $container) {
			$plugin = new class($container->get(DispatcherInterface::class), (array) PluginHelper::getPlugin('system', 'pnptcboom'))
				extends CMSPlugin implements SubscriberInterface {
				public static function getSubscribedEvents(): array
				{
					return ['onAfterInitialise' => 'boom'];
				}

				public function boom(): void
				{
					if (empty($_SERVER['HTTP_X_PNPTC_BOOM']))
					{
						return;
					}

					ini_set('zend.exception_ignore_args', '0');
					ini_set('zend.exception_string_param_max_len', '15');
					$inner = function (string $value) {
						$previous = new \RuntimeException("pnptc-previous token: pnptcTok123\nFORGED");
						$message  = 'pnptc-boom-marker password=pnptcMsg1 db=' . Factory::getApplication()->get('password')
							. ' at ' . JPATH_ROOT . '/index.php';
						throw new \Error($message, 0, $previous);
					};
					$inner('argSECRET1');
				}
			};
			$plugin->setApplication(Factory::getApplication());

			return $plugin;
		});
	}
};
PHP;

	zip(ROOT . '/pnptc/pnptcboom.zip', [
		'pnptcboom.xml'         => '<?xml version="1.0"?><extension type="plugin" group="system" method="upgrade">'
			. '<name>plg_system_pnptcboom</name><version>1.0.0</version>'
			. '<files><folder plugin="pnptcboom">services</folder></files></extension>',
		'services/provider.php' => $provider,
	]);
}

function errorOutput(string $admin): void
{
	boomPlugin();
	[$code, $output] = cli('extension:install', '--path=' . ROOT . '/pnptc/pnptcboom.zip', '--no-interaction');
	sql("UPDATE #__extensions SET enabled = 1 WHERE element = 'pnptcboom'");
	check('S1 fixture installed', $code === 0, "exit $code");

	preg_match("#\\\$log_path\s*=\s*'([^']+)'#", file_get_contents(ROOT . '/configuration.php'), $m);
	$logFile = ($m[1] ?? ROOT . '/administrator/logs') . '/plg_system_panopticon.php';
	$secrets = ['argSECRET1', getenv('DB_PASS'), 'pnptcMsg1', 'pnptcTok123'];

	foreach (['anonymous' => [], 'super user token' => ["Authorization: Bearer $admin", "X-Joomla-Token: $admin"]] as $who => $auth)
	{
		$headers = [];
		$ch      = curl_init(HOST . '/api/index.php/v1/panopticon/extensions');
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER     => array_merge(['User-Agent: panopticon/2.6.0', 'X-Pnptc-Boom: 1'], $auth),
			CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers) {
				$headers[] = strtolower(trim($line));

				return strlen($line);
			},
		]);
		$body   = (string) curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

		$leaks = array_filter(
			array_merge($secrets, ['pnptc-', '/var/www', 'SITE_ROOT', joomlaVersion(), PHP_VERSION, '@', '#0', 'pnptcboom']),
			fn($needle) => str_contains($body, $needle)
		);
		check("S1 generic answer [$who]", $status === 500 && $leaks === [],
			"HTTP $status, " . strlen($body) . ' bytes, ' . count($leaks) . ' forbidden strings present');
		check("S1 content type [$who]", (bool) preg_grep('#^content-type: text/plain#', $headers));

		$reference = preg_match('/Reference: ([a-f0-9]{12})/', $body, $m) ? $m[1] : '';
		$log       = is_file($logFile) ? file_get_contents($logFile) : '';
		check("S1 details logged [$who]", $reference !== '' && str_contains($log, $reference)
			&& str_contains($log, 'pnptc-boom-marker') && str_contains($log, 'pnptc-previous') && str_contains($log, 'pnptcboom'));
	}

	$log     = is_file($logFile) ? file_get_contents($logFile) : '';
	$present = array_keys(array_filter($secrets, fn($s) => str_contains($log, $s)));
	check('S1 log free of arguments and credentials', $log !== '' && $present === [] && !str_contains($log, "\nFORGED"),
		$log === '' ? 'no log' : 'present: ' . implode(',', $present));

	$id = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pnptcboom'");
	cli('extension:remove', (string) $id, '--no-interaction');
	check('S1 fixture removed', value("SELECT COUNT(*) FROM #__extensions WHERE element = 'pnptcboom'") == 0);
}

function tmpPath(): string
{
	preg_match("#\\\$tmp_path\s*=\s*'([^']+)'#", file_get_contents(ROOT . '/configuration.php'), $m);

	return $m[1];
}

function updateFiles(string $admin): void
{
	$tmp      = tmpPath();
	$config   = ROOT . '/administrator/components/com_joomlaupdate/update.php';
	$sentinel = "<?php // pnptc sentinel\n";
	$canary   = ROOT . '/pnptc-canary.zip';
	file_put_contents($canary, 'canary');
	@symlink($canary, "$tmp/pnptc-link.zip");
	@symlink(ROOT . '/pnptc-nowhere.zip', "$tmp/pnptc-dangling.zip");
	check('S2 link fixtures', is_link("$tmp/pnptc-link.zip") && is_link("$tmp/pnptc-dangling.zip"));

	$names = [
		'parent' => '../pnptc-canary.zip', 'configuration' => '../configuration.php', 'subdirectory' => 'sub/x.zip',
		'backslash' => '..\\pnptc-canary.zip', 'nul byte' => "x.zip\0.php", 'quote' => "x',//.zip", 'hidden' => '.x.zip',
		'not a zip' => 'x.php', 'absolute' => '/etc/passwd', 'trailing newline' => "x.zip\n", 'array' => ['x.zip'],
		'link out of tmp' => 'pnptc-link.zip', 'dangling link' => 'pnptc-dangling.zip',
	];

	foreach ($names as $label => $name)
	{
		file_put_contents($config, $sentinel);
		$response = http('POST', 'v1/panopticon/core/update/activate', $admin, ['basename' => $name]);
		check("S2 activate refuses [$label]", $response['status'] === 400 && @file_get_contents($config) === $sentinel,
			'HTTP ' . $response['status'] . (@file_get_contents($config) === $sentinel ? '' : ', update file rewritten'));
	}

	@unlink($config);

	foreach (['parent' => '../pnptc-canary.zip', 'absolute' => $canary, 'array' => ['x.zip']] as $label => $name)
	{
		$response = http('POST', 'v1/panopticon/core/update/postupdate', $admin, ['basename' => $name]);
		check("S2 postupdate refuses [$label]", $response['status'] === 400 && is_file($canary),
			'HTTP ' . $response['status'] . (is_file($canary) ? '' : ', file outside tmp deleted'));
		file_put_contents($canary, 'canary');
	}

	file_put_contents(ROOT . '/pnptc/evil.php', str_repeat('x', 64));
	zip(ROOT . '/pnptc/pnptc-link.zip', ['a.txt' => 'a']);
	$urls = [
		'not a zip'       => HOST . '/pnptc/evil.php',
		'link out of tmp' => HOST . '/pnptc/pnptc-link.zip',
		'file scheme'     => 'file://' . $canary,
	];

	foreach ($urls as $label => $url)
	{
		$response = http('POST', 'v1/panopticon/core/update/download/chunked', $admin, ['url' => $url, 'size' => 64]);
		$intact   = file_get_contents($canary) === 'canary' && !is_file("$tmp/evil.php");
		check("S2 chunked download refuses [$label]", $response['status'] === 400 && $intact,
			'HTTP ' . $response['status'] . ($intact ? '' : ', file written'));
		file_put_contents($canary, 'canary');
		@unlink("$tmp/evil.php");
	}

	@unlink("$tmp/pnptc-link.zip");
	@unlink("$tmp/pnptc-dangling.zip");
	@unlink($canary);
	@unlink($config);
}

/** The sequence of the central server: it sends neither a URL nor a file name. */
function updateFlowFromFeed(string $admin): void
{
	$tmp    = tmpPath();
	$config = ROOT . '/administrator/components/com_joomlaupdate/update.php';
	$name   = 'Joomla_99.0.0-Stable-Update_Package.zip';
	$url    = HOST . "/pnptc/$name?download=1";
	zip(ROOT . "/pnptc/$name", ['pnptc-marker.txt' => str_repeat('y', 4096)]);
	file_put_contents(ROOT . '/pnptc/core.xml', '<?xml version="1.0"?><updates><update><name>Joomla</name><element>joomla</element>'
		. '<type>file</type><version>99.0.0</version><downloads><downloadurl type="full" format="zip">' . $url
		. '</downloadurl></downloads><tags><tag>stable</tag></tags><targetplatform name="joomla" version="[456]\..*"/></update></updates>');
	$eid  = (int) value("SELECT extension_id FROM #__extensions WHERE type = 'file' AND element = 'joomla'");
	$site = (int) value("SELECT update_site_id FROM #__update_sites_extensions WHERE extension_id = $eid");
	sql("DELETE FROM #__updates WHERE extension_id = $eid");
	sql("INSERT INTO #__updates (update_site_id, extension_id, name, description, element, type, folder, client_id, version, data, "
		. "detailsurl, infourl, changelogurl, extra_query) VALUES ($site, $eid, 'Joomla', '', 'joomla', 'file', '', 0, '99.0.0', '', '"
		. HOST . "/pnptc/core.xml', '', '', '')");

	$post = [];

	for ($i = 0; $i < 5; $i++)
	{
		$response   = http('POST', 'v1/panopticon/core/update/download/chunked', $admin, $post);
		$attributes = $response['json']['data']['attributes'] ?? null;

		if (empty($attributes) || !empty($attributes['done']) || !empty($attributes['error']))
		{
			break;
		}

		$post = array_intersect_key($attributes, array_flip(['url', 'size', 'offset', 'chunk_index']));
	}

	check('S2 flow chunked download', !empty($attributes['done']) && ($attributes['basename'] ?? '') === $name && is_file("$tmp/$name"),
		'HTTP ' . $response['status'] . ' basename=' . var_export($attributes['basename'] ?? null, true));

	$response   = http('POST', 'v1/panopticon/core/update/activate', $admin);
	$attributes = $response['json']['data']['attributes'] ?? [];
	check('S2 flow activate without name', $response['status'] === 200 && ($attributes['file'] ?? '') === $name
		&& ($attributes['filesize'] ?? 0) > 0, 'HTTP ' . $response['status'] . ' file=' . var_export($attributes['file'] ?? null, true));

	$extractionSetup = [];
	defined('_JOOMLA_UPDATE') || define('_JOOMLA_UPDATE', 1);
	is_file($config) && include $config;
	check('S2 flow update file values', ($extractionSetup['security.password'] ?? null) === ($attributes['password'] ?? '')
		&& ($extractionSetup['setup.sourcefile'] ?? null) === "$tmp/$name" && ($extractionSetup['setup.destdir'] ?? null) === ROOT);

	$response = http('POST', 'v1/panopticon/core/update/postupdate', $admin);
	check('S2 flow postupdate without name', $response['status'] < 300 && !is_file($config), brief($response));
	check('S2 flow postupdate removes package', !is_file("$tmp/$name"));

	sql("DELETE FROM #__updates WHERE extension_id = $eid");
	@unlink("$tmp/$name");
}

const SUMS = 'https://sums.test/pnptc';

/** Puts a body where a source with base URL SUMS/$dir would serve the list of this Joomla version. */
function publishList(string $dir, string $body): void
{
	$path = ROOT . "/$dir/joomla/" . joomlaVersion();
	@mkdir($path, 0755, true);
	file_put_contents("$path/sha256_squash.json.gz", $body);
}

function listBody(array $list): string
{
	return gzencode(json_encode((object) $list));
}

function squashed(string $file): string
{
	return hash('sha256', preg_replace('#[\n\r\t\s\v]+#ms', ' ', file_get_contents($file)));
}

/** @param mixed $base NULL to send no source at all. */
function prepare(string $admin, $base): array
{
	$query = $base === null ? '' : '?' . http_build_query(['checksumsBaseUrl' => $base]);

	return http('GET', "v1/panopticon/core/checksum/prepare$query", $admin);
}

function listed(): int
{
	return (int) value('SELECT COUNT(*) FROM #__panopticon_coresums');
}

function refused(string $admin, string $label, $base, int $status): void
{
	sql('DELETE FROM #__panopticon_coresums');
	sql("INSERT INTO #__panopticon_coresums (path, checksum) VALUES ('pnptc-stale', 'x')");
	$response = prepare($admin, $base);
	$step     = http('GET', 'v1/panopticon/core/checksum/step/0', $admin);
	check("C6 refused [$label]", $response['status'] === $status && listed() === 0 && $step['status'] === 412,
		"HTTP {$response['status']}, rows " . listed() . ", step HTTP {$step['status']}");
}

function invalidFiles(string $admin): array
{
	$invalid = [];
	$last    = 0;

	for ($i = 0; $i < 50; $i++)
	{
		$response = http('GET', "v1/panopticon/core/checksum/step/$last", $admin);
		$invalid  = array_merge($invalid, $response['json']['invalidFiles'] ?? ['(no answer: HTTP ' . $response['status'] . ')']);

		if ($response['json']['done'] ?? true)
		{
			break;
		}

		$last = $response['json']['last_id'];
	}

	sort($invalid);

	return $invalid;
}

function checksums(string $admin): void
{
	@mkdir(ROOT . '/pnptc/files', 0755, true);
	$good  = ['index.php' => squashed(ROOT . '/index.php')];
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . '/libraries/src', FilesystemIterator::SKIP_DOTS));

	foreach ($files as $file)
	{
		$good[substr($file->getPathname(), strlen(ROOT) + 1)] = squashed($file->getPathname());

		if (count($good) >= 320)
		{
			break;
		}
	}

	file_put_contents(ROOT . '/pnptc/files/modified.txt', 'original');
	$good['pnptc/files/modified.txt'] = squashed(ROOT . '/pnptc/files/modified.txt');
	file_put_contents(ROOT . '/pnptc/files/modified.txt', 'changed');
	$good['pnptc/files/absent.txt'] = str_repeat('0', 64);
	// A directory kept outside the site and linked into it, and a link to something which is not a regular file.
	@mkdir('/tmp/pnptc-shared');
	file_put_contents('/tmp/pnptc-shared/same.txt', 'same');
	file_put_contents('/tmp/pnptc-shared/other.txt', 'changed');
	@symlink('/tmp/pnptc-shared', ROOT . '/pnptc/files/linked');
	@symlink('/dev/zero', ROOT . '/pnptc/files/device');
	$good['pnptc/files/linked/same.txt']  = hash('sha256', 'same');
	$good['pnptc/files/linked/other.txt'] = hash('sha256', 'original');
	$good['pnptc/files/device']           = hash('sha256', '');

	publishList('pnptc/good', listBody($good));
	// What the former fallback address would serve.
	publishList('checksums', listBody($good));

	$url = SUMS . '/good';

	foreach ([
		'no source' => null, 'empty' => '', 'http' => 'http://sums.test/pnptc/good', 'user info' => 'https://u@sums.test/pnptc/good',
		'query' => "$url?x=1", 'array' => [$url], 'file scheme' => 'file:///var/www/html/pnptc/good',
	] as $label => $base)
	{
		refused($admin, $label, $base, 412);
	}

	refused($admin, 'redirect to http', 'https://sums.test/pnptc-to-http', 424);
	refused($admin, 'untrusted certificate', 'https://untrusted.test/pnptc/good', 424);
	refused($admin, 'not found', SUMS . '/nothing', 424);

	$hash = str_repeat('0', 64);
	$bad  = [
		'compressed too large' => random_bytes(5 * 1048576),
		'unpacked too large'   => gzencode('{"a":"' . str_repeat(' ', 17 * 1048576) . '"}'),
		'not gzip'             => '{}',
		'empty list'           => gzencode('{}'),
		'JSON list'            => gzencode('["a"]'),
		'bad hash'             => listBody(['index.php' => 'abc']),
		'parent path'          => listBody(['index.php' => $hash, '../x' => $hash]),
		'absolute path'        => listBody(['/etc/passwd' => $hash]),
		'backslash'            => listBody(['a\\b' => $hash]),
		'nul byte'             => listBody(["a\0b" => $hash]),
	];
	$number = 0;

	foreach ($bad as $label => $body)
	{
		$dir = 'pnptc/bad' . $number++;
		publishList($dir, $body);
		refused($admin, $label, "https://sums.test/$dir", 424);
	}

	$response = prepare($admin, $url);
	check('C6 list loaded', $response['status'] === 200 && $response['json'] === true && listed() === count($good),
		"HTTP {$response['status']}, rows " . listed() . ' of ' . count($good));
	$invalid = invalidFiles($admin);
	check('C6 modified and absent files reported, linked directory compared',
		$invalid === ['pnptc/files/absent.txt', 'pnptc/files/device', 'pnptc/files/linked/other.txt', 'pnptc/files/modified.txt'],
		implode(' ', array_slice($invalid, 0, 6)));

	sql('DELETE FROM #__panopticon_coresums');
	$response = prepare($admin, 'https://sums.test/pnptc-to-https');
	check('C6 redirect within HTTPS followed', $response['status'] === 200 && listed() === count($good), "HTTP {$response['status']}");

	$log = (string) @file_get_contents('/tmp/pnptc-tls.log');
	check('C6 lab log records requests', str_contains($log, 'sums.test /pnptc/good/'));
	check('C6 no request to the former fallback', !str_contains($log, 'getpanopticon.com'));

	sql('DELETE FROM #__panopticon_coresums');
	@unlink(ROOT . '/pnptc/files/linked');
	@unlink(ROOT . '/pnptc/files/device');
}

/** An address which is not http(s) must not be contacted at all, not even to learn the size. */
function addresses(string $admin): void
{
	@unlink('/tmp/pnptc-connections');
	$code     = '$s = stream_socket_server("tcp://127.0.0.1:2121"); while ($c = stream_socket_accept($s, 90)) '
		. '{ file_put_contents("/tmp/pnptc-connections", "x", FILE_APPEND); fclose($c); }';
	$listener = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
	sleep(1);
	$response = http('POST', 'v1/panopticon/core/update/download/chunked', $admin, ['url' => 'ftp://127.0.0.1:2121/x.zip']);
	$contacts = strlen((string) @file_get_contents('/tmp/pnptc-connections'));
	proc_terminate($listener);
	check('B3 foreign scheme not contacted', $response['status'] === 400 && $contacts === 0,
		"HTTP {$response['status']}, $contacts connection(s)");
}

/**
 * The extension list asks the update servers on every request, unless the caller allows a cache time (in hours).
 */
function updateCache(string $admin): void
{
	$site    = (int) value("SELECT update_site_id FROM #__update_sites WHERE location LIKE '%/pnptc/pnptcurl.xml'");
	$checked = fn() => (int) value("SELECT last_check_timestamp FROM #__update_sites WHERE update_site_id = $site");
	$eid     = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pnptcurl'");
	$offered = function (string $query = '') use ($admin, $eid) {
		$response = http('GET', "v1/panopticon/extensions?page[limit]=10000$query", $admin);
		$items    = array_column(array_column($response['json']['data'] ?? [], 'attributes'), null, 'extension_id');

		return $items[$eid]['new_version'] ?? null;
	};

	foreach ([
		         'without a parameter'        => [60, '', true],
		         'inside the allowed time'    => [3600, '&timeout=6', false],
		         'outside the allowed time'   => [7 * 3600, '&timeout=6', true],
		         'forced despite the timeout' => [3600, '&timeout=6&force=1', true],
	         ] as $label => [$age, $query, $refresh])
	{
		$stamp = time() - $age;
		sql("UPDATE #__update_sites SET last_check_timestamp = $stamp, enabled = 1 WHERE update_site_id = $site");
		$offered($query);
		check("B9 update information $label", ($checked() !== $stamp) === $refresh, $checked() === $stamp ? 'kept' : 'refreshed');
	}

	$feed     = ROOT . '/pnptc/pnptcurl.xml';
	$previous = file_get_contents($feed);
	$before   = $offered();

	updateFeed('pnptcurl', '3.0.0');
	check('B9 a new version shows on the next normal request', ($new = $offered()) === '3.0.0', "$before -> $new");

	rename($feed, "$feed.away");
	$during = $offered();
	rename("$feed.away", $feed);
	$after = $offered();
	check('B9 the update is back after a feed outage', $after === '3.0.0', 'during ' . ($during ?? 'none') . ', after ' . ($after ?? 'none'));

	file_put_contents($feed, $previous);
	$offered();
}

function hardening(string $admin): void
{
	errorOutput($admin);
	updateFiles($admin);
	updateFlowFromFeed($admin);
	addresses($admin);
	updateCache($admin);
	checksums($admin);
	feedFetches($admin);
	coreDownload($admin);
}

const LEGACY_CDN = 'https://cdn.akeeba.com/updates/pkg_panopticon.xml';
const LEGACY_S3  = 'https://akeeba-cdn.s3.amazonaws.com/updates/pkg_panopticon.xml';
const MIRROR     = 'https://mirror.example.invalid/pkg_panopticon.xml';

function addUpdateSite(string $location, array $extensionIds, int $enabled = 1): int
{
	sql("INSERT INTO #__update_sites (name, type, location, enabled, last_check_timestamp, extra_query) "
		. "VALUES ('pnptc', 'extension', '$location', $enabled, 0, '')");
	$id = (int) value('SELECT MAX(update_site_id) FROM #__update_sites');

	foreach ($extensionIds as $eid)
	{
		sql("INSERT INTO #__update_sites_extensions (update_site_id, extension_id) VALUES ($id, $eid)");
	}

	return $id;
}

function addUpdate(int $site, int $eid): void
{
	sql("INSERT INTO #__updates (update_site_id, extension_id, name, description, element, type, folder, client_id, version, data, "
		. "detailsurl, infourl, changelogurl, extra_query) VALUES ($site, $eid, 'pnptc', '', 'pnptc', 'package', '', 0, '9.9.9', '', '', '', '', '')");
}

function mapping(int $site): array
{
	return array_map('intval', array_column(
		sql("SELECT extension_id FROM #__update_sites_extensions WHERE update_site_id = $site ORDER BY extension_id"), 'extension_id'
	));
}

function upgrade(): void
{
	[$code] = cli('extension:install', '--path=/tmp/upstream.zip', '--no-interaction');
	$pkg    = (int) value("SELECT extension_id FROM #__extensions WHERE type = 'package' AND element = 'pkg_panopticon'");
	$cdn    = (int) value("SELECT update_site_id FROM #__update_sites WHERE location = '" . LEGACY_CDN . "'");
	check('J-03 upgrade: upstream 1.2.2 installed', $code === 0 && $pkg > 0 && $cdn > 0 && mapping($cdn) === [$pkg],
		"exit $code, package $pkg, site $cdn");

	// As on a real site, the upgrade does not follow the installation at once: the web server looks for changed PHP
	// files only every two seconds, and Joomla! caches language files by their modification time in whole seconds.
	sleep(3);
	$token  = trim(file_get_contents('/tmp/pnptc-token'));
	$status = http('GET', 'v1/panopticon/extensions', $token)['status'];
	check('J-03 upgrade: token works on 1.2.2', $status === 200, "HTTP $status");

	// Controls: another extension with its own site, one sharing a legacy row, and a mirror of the connector.
	$other  = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pnptcurl'");
	$own    = addUpdateSite('https://other.example.invalid/feed.xml', [$other]);
	$same   = addUpdateSite(LEGACY_CDN . '?other', [$pkg]);
	$shared = addUpdateSite(LEGACY_S3, [$pkg, $other], 0);
	$mirror = addUpdateSite(MIRROR, [$pkg]);
	$orphan = addUpdateSite(LEGACY_S3, []);
	$spare  = addUpdateSite(MIRROR, []);
	sql('DELETE FROM #__updates');
	addUpdate($cdn, $pkg);
	addUpdate($shared, $pkg);
	addUpdate($shared, $other);
	addUpdate($own, $other);
	addUpdate($mirror, $pkg);
	sql("INSERT INTO #__panopticon_coresums (path, checksum) VALUES ('pnptc-keep', 'marker')");
	sql("UPDATE #__extensions SET params = '{\"sysinfo\":\"0\",\"allow_remote_install\":\"1\"}' WHERE element = 'com_panopticon' AND type = 'component'");

	$data = fn() => [
		value("SELECT COUNT(*) FROM #__panopticon_coresums WHERE path = 'pnptc-keep'"),
		value("SELECT params FROM #__extensions WHERE element = 'com_panopticon' AND type = 'component'"),
		value("SELECT profile_value FROM #__user_profiles WHERE profile_key = 'joomlatoken.token' AND user_id = "
			. "(SELECT id FROM #__users WHERE username = 'admin')"),
	];
	$sites = fn() => [
		sql("SELECT update_site_id, location, enabled FROM #__update_sites WHERE update_site_id IN ($cdn, $same, $shared, $mirror, $own) ORDER BY 1"),
		sql("SELECT update_site_id, extension_id FROM #__update_sites_extensions WHERE update_site_id IN ($cdn, $same, $shared, $mirror, $own) ORDER BY 1, 2"),
		sql('SELECT update_site_id, extension_id FROM #__updates ORDER BY 1, 2'),
	];
	$before = $data();
	$parts  = fn() => sql("SELECT extension_id, type, folder, element FROM #__extensions WHERE element LIKE '%panopticon%' "
		. "OR element LIKE '%custosio%' ORDER BY extension_id");
	$original = $parts();

	foreach (['upgrade', 'reinstall'] as $step)
	{
		if ($step === 'reinstall')
		{
			// The request checking the token lets Joomla refresh, and empty, the enabled update sites.
			sql('DELETE FROM #__updates');
			addUpdate($shared, $other);
			addUpdate($own, $other);
			addUpdate($mirror, $pkg);
		}

		[$code, $output] = cli('extension:install', '--path=/tmp/connector.zip', '--no-interaction');
		check("J-03 $step: install", $code === 0, "exit $code" . ($code ? " $output" : ''));
		$manifest = json_decode((string) value("SELECT manifest_cache FROM #__extensions WHERE extension_id = $pkg"), true);
		// Exactly the version under test, which has to be newer than the upstream release it replaces.
		$expected = (string) getenv('PNPTC_VERSION');
		check("J-03 $step: fork version", ($manifest['version'] ?? null) === $expected && version_compare($expected, '1.2.2', '>'),
			'version ' . ($manifest['version'] ?? '?') . ", expected $expected");
		$location = (string) getenv('PNPTC_SITE');
		check("J-03 $step: own feed recorded once", $location === ''
			|| value("SELECT COUNT(*) FROM #__update_sites s JOIN #__update_sites_extensions m USING (update_site_id) "
				. "WHERE s.location = '$location' AND m.extension_id = $pkg") == 1);
		check("J-03 $step: legacy site removed",
			value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $cdn") == 0 && mapping($cdn) === []);
		check("J-03 $step: shared legacy site keeps the other extension",
			mapping($shared) === [$other] && value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $shared") == 1);
		check("B2 $step: unused upstream site removed, other unused site kept",
			value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $orphan") == 0
			&& value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $spare") == 1);
		check("J-03 $step: other sites untouched",
			mapping($same) === [$pkg] && mapping($mirror) === [$pkg] && mapping($own) === [$other]);
		$updates = array_map(fn($r) => $r['update_site_id'] . ':' . $r['extension_id'], $sites()[2]);
		$expect  = ["$own:$other", "$shared:$other", "$mirror:$pkg"];
		sort($updates);
		sort($expect);
		check("J-03 $step: update records", $updates === $expect, implode(' ', $updates) . ' expected ' . implode(' ', $expect));
		check("J-03 $step: data and token kept", $data() === $before);
		check("J-03 $step: the same five extensions, no second installation", count($original) === 5 && $parts() === $original,
			json_encode($parts()));
		displayNames("J-03 $step", $token);
		check("J-03 $step: token works", http('GET', 'v1/panopticon/extensions', $token)['status'] === 200);
		check("J-03 $step: plugins enabled",
			value("SELECT COUNT(*) FROM #__extensions WHERE type = 'plugin' AND element = 'panopticon' AND enabled = 1") == 3);
	}

	// A removal which fails half way must leave everything as it was.
	$blocked = addUpdateSite(LEGACY_CDN, [$pkg]);
	sql('DELETE FROM #__updates');
	addUpdate($blocked, $pkg);
	sql('CREATE TRIGGER pnptc_block BEFORE DELETE ON #__update_sites FOR EACH ROW '
		. "BEGIN IF OLD.location = '" . LEGACY_CDN . "' THEN SIGNAL SQLSTATE '45000'; END IF; END");
	[$code, $output] = cli('extension:install', '--path=/tmp/connector.zip', '--no-interaction');
	check('B2 failing removal does not fail the installation', $code === 0, "exit $code");
	check('B2 failing removal changes nothing', mapping($blocked) === [$pkg]
		&& value("SELECT COUNT(*) FROM #__updates WHERE update_site_id = $blocked") == 1
		&& value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $blocked") == 1,
		'links ' . count(mapping($blocked)));
	sql('DROP TRIGGER pnptc_block');
	[$code] = cli('extension:install', '--path=/tmp/connector.zip', '--no-interaction');
	check('B2 removal succeeds afterwards', $code === 0 && value("SELECT COUNT(*) FROM #__update_sites WHERE update_site_id = $blocked") == 0);

	// Remove the control rows so that the residue check of the uninstallation sees the connector only.
	$ids = "$same, $shared, $mirror, $own, $spare";
	sql("DELETE FROM #__update_sites_extensions WHERE update_site_id IN ($ids)");
	sql("DELETE FROM #__update_sites WHERE update_site_id IN ($ids)");
	sql('DELETE FROM #__updates');
}

function uninstall(): void
{
	$id = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pkg_panopticon'");
	[$code, $output] = cli('extension:remove', (string) $id, '--no-interaction');
	check('J-03 uninstall', $code === 0, "exit $code" . ($code ? " $output" : ''));

	$residue = [
		'table'       => array_map('current', sql("SHOW TABLES LIKE 'jtest_panopticon%'")),
		'extensions'  => sql("SELECT type, element FROM #__extensions WHERE element LIKE '%panopticon%'"),
		'updatesites' => sql("SELECT location FROM #__update_sites WHERE location LIKE '%panopticon%' OR name LIKE '%Panopticon%' "
			. "OR name LIKE '%Custosio%' OR location LIKE '%updates.test/connector/%'"),
		'schemas'     => sql('SELECT s.extension_id FROM #__schemas s LEFT JOIN #__extensions e USING (extension_id) WHERE e.extension_id IS NULL'),
		'assets'      => sql("SELECT name FROM #__assets WHERE name LIKE '%panopticon%'"),
		'menu'        => sql("SELECT title FROM #__menu WHERE link LIKE '%panopticon%'"),
		'files'       => array_values(array_filter(
			array_merge(
				glob(ROOT . '/{,administrator/,api/}components/com_panopticon', GLOB_BRACE),
				glob(ROOT . '/plugins/*/panopticon'),
				glob(ROOT . '/{,administrator/}language/*/*panopticon*', GLOB_BRACE),
				glob(ROOT . '/{,administrator/}manifests/*/*panopticon*', GLOB_BRACE)
			)
		)),
	];

	foreach ($residue as $kind => $rows)
	{
		check("J-03 uninstall residue[$kind]", $rows === [], $rows === [] ? '' : json_encode($rows, JSON_UNESCAPED_SLASHES));
	}

	$probe = http('GET', 'v1/panopticon/extensions', trim(file_get_contents('/tmp/pnptc-token')));
	check('J-03 routes gone', $probe['status'] === 404, 'HTTP ' . $probe['status']);
}

if (($argv[1] ?? '') === 'uninstall')
{
	uninstall();
}
elseif (($argv[1] ?? '') === 'core-source')
{
	coreSourceType($argv[2] === 'collection' ? 'collection' : 'tuf');
}
elseif (($argv[1] ?? '') === 'channel')
{
	require __DIR__ . '/channel.php';

	try
	{
		channel();
	}
	catch (Throwable $e)
	{
		report('FAIL', 'channel aborted', get_class($e) . ': ' . $e->getMessage() . ' line ' . $e->getLine());
	}
}
elseif (($argv[1] ?? '') === 'upgrade')
{
	try
	{
		upgrade();
	}
	catch (Throwable $e)
	{
		report('FAIL', 'upgrade aborted', get_class($e) . ': ' . $e->getMessage() . ' line ' . $e->getLine());
	}
}
else
{
	installation();
	[$code, $output] = cli('panopticon:token:get', '-u', 'admin', '--no-ansi', '-q');
	$lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
	$admin = end($lines) ?: '';

	if (!check('J-01 CLI token', $code === 0 && preg_match('#^[A-Za-z0-9+/=]+$#', $admin) === 1, "exit $code"))
	{
		exit(1);
	}

	file_put_contents('/tmp/pnptc-token', $admin);
	chmod('/tmp/pnptc-token', 0600);

	foreach (['authorisation', 'reading', 'writing', 'hardening', 'coreOrigin', 'reinstall'] as $phase)
	{
		try
		{
			$phase($admin);
		}
		catch (Throwable $e)
		{
			report('FAIL', "$phase aborted", get_class($e) . ': ' . $e->getMessage() . ' line ' . $e->getLine());
		}
	}
}

echo "failed checks: $failures", PHP_EOL;
exit($failures ? 1 : 0);
