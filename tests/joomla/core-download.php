<?php
/*
 * The chunked core update download compares the finished package with the update source. Loaded by check.php.
 *
 * Two sources are simulated on the local web server: a signed TUF repository, as Joomla 5.1 and later use for the
 * core, and an XML update feed. The package is a harmless file of random bytes; nothing is installed.
 *
 * With TUF a package without known hashes is rejected; with an XML feed it stays unverified.
 */

const CORE_PACKAGE = 'Joomla_99.0.0-Stable-Update_Package.zip';

/** Canonical JSON as TUF signs it. */
function canonical(array $data): string
{
	$sort = function (array &$data) use (&$sort): void {
		foreach ($data as &$value)
		{
			is_array($value) && $sort($value);
		}

		array_is_list($data) || ksort($data, SORT_STRING);
	};
	$sort($data);

	return json_encode($data, JSON_UNESCAPED_SLASHES);
}

/**
 * Writes a TUF repository with one target below the web root and returns its root metadata.
 *
 * @param   array<string,string>  $hashes  Algorithm => digest of the target.
 */
function tufRepository(int $length, array $hashes, string $url, array $custom = []): string
{
	$pair   = sodium_crypto_sign_keypair();
	$key    = ['keytype' => 'ed25519', 'scheme' => 'ed25519', 'keyid_hash_algorithms' => ['sha256', 'sha512'],
		'keyval' => ['public' => bin2hex(sodium_crypto_sign_publickey($pair))]];
	$keyId  = hash('sha256', canonical($key));
	$role   = ['keyids' => [$keyId], 'threshold' => 1];
	$common = ['spec_version' => '1.0', 'version' => 1, 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)];
	$sign   = fn(array $signed): string => json_encode([
		'signatures' => [['keyid' => $keyId, 'sig' => bin2hex(sodium_crypto_sign_detached(canonical($signed), sodium_crypto_sign_secretkey($pair)))]],
		'signed'     => $signed,
	], JSON_UNESCAPED_SLASHES);
	$meta   = fn(string $json): array => ['version' => 1, 'length' => strlen($json), 'hashes' => ['sha256' => hash('sha256', $json)]];

	$targets  = $sign($common + ['_type' => 'targets', 'targets' => [CORE_PACKAGE => [
		'length' => $length,
		'hashes' => $hashes,
		'custom' => $custom + [
			'name' => 'Joomla! 99.0.0', 'element' => 'joomla', 'type' => 'file', 'client' => 'administrator',
			'version' => '99.0.0', 'stability' => 'stable', 'targetplatform' => ['name' => 'joomla', 'version' => '.*'],
			'downloads' => [['url' => $url, 'type' => 'full', 'format' => 'zip']],
		],
	]]]);
	$snapshot = $sign($common + ['_type' => 'snapshot', 'meta' => ['targets.json' => $meta($targets)]]);
	$dir      = ROOT . '/pnptc/tuf';
	@mkdir($dir, 0755, true);
	file_put_contents("$dir/1.targets.json", $targets);
	file_put_contents("$dir/1.snapshot.json", $snapshot);
	file_put_contents("$dir/timestamp.json", $sign($common + ['_type' => 'timestamp', 'meta' => ['snapshot.json' => $meta($snapshot)]]));

	return $sign($common + ['_type' => 'root', 'consistent_snapshot' => true, 'keys' => [$keyId => $key],
			'roles' => ['root' => $role, 'targets' => $role, 'snapshot' => $role, 'timestamp' => $role]]);
}

/** Writes an XML update feed with one release. */
function xmlFeed(array $hashes, string $url): void
{
	$sums = '';

	foreach ($hashes as $algorithm => $digest)
	{
		$sums .= "<$algorithm>$digest</$algorithm>";
	}

	file_put_contents(ROOT . '/pnptc/core-sums.xml', '<?xml version="1.0"?><updates><update><name>Joomla</name>'
		. '<element>joomla</element><type>file</type><version>99.0.0</version><downloads>'
		. '<downloadurl type="full" format="zip">' . $url . '</downloadurl></downloads>' . $sums
		. '<tags><tag>stable</tag></tags><targetplatform name="joomla" version="[456]\..*"/></update></updates>');
}

/**
 * What Joomla stores for the core update site: 'tuf', or 'collection' for an XML feed. The lab has no Joomla update
 * server; checks which download an arbitrary file as the core package need the latter.
 */
function coreSourceType(string $type): void
{
	sql("UPDATE #__update_sites s JOIN #__update_sites_extensions m USING (update_site_id) "
		. "JOIN #__extensions e USING (extension_id) SET s.type = '$type' WHERE e.type = 'file' AND e.element = 'joomla'");
}

/**
 * The request sequence of the central server: no URL at first, then the values of the previous answer. The first chunk
 * size is asked for every time, so that the download needs several requests.
 *
 * @param   callable|null  $interrupt  Called once, between the first and the second request.
 *
 * @return  array{0: array, 1: int, 2: bool}  Last attributes, number of requests, `check` seen before the end.
 */
function downloadCore(string $admin, ?callable $interrupt = null): array
{
	$post  = [];
	$early = false;

	for ($i = 1; $i <= 8; $i++)
	{
		$response   = http('POST', 'v1/panopticon/core/update/download/chunked', $admin, $post);
		$attributes = $response['json']['data']['attributes'] ?? ['error' => brief($response)];

		if (!empty($attributes['done']) || !empty($attributes['error']))
		{
			break;
		}

		$early = $early || isset($attributes['check']);
		$i === 1 && $interrupt && $interrupt();
		$post  = array_intersect_key($attributes, array_flip(['url', 'size', 'offset'])) + ['chunk_index' => 1];
	}

	return [$attributes, $i, $early];
}

function coreDownload(string $admin): void
{
	$eid      = (int) value("SELECT extension_id FROM #__extensions WHERE type = 'file' AND element = 'joomla'");
	$site     = (int) value("SELECT update_site_id FROM #__update_sites_extensions WHERE extension_id = $eid");
	$original = sql("SELECT location, type, enabled FROM #__update_sites WHERE update_site_id = $site")[0];
	$metadata = sql("SELECT * FROM #__tuf_metadata WHERE update_site_id = $site")[0] ?? null;
	$quote    = fn(?string $text): string => $text === null ? 'NULL' : "'" . addslashes($text) . "'";
	$local    = tmpPath() . '/' . CORE_PACKAGE;
	$served   = ROOT . '/pnptc/sums/' . CORE_PACKAGE;
	$url      = HOST . '/pnptc/sums/' . CORE_PACKAGE;
	@mkdir(dirname($served), 0755, true);
	$metadata === null && sql("INSERT INTO #__tuf_metadata (update_site_id, root) VALUES ($site, '')");

	$good    = random_bytes(400001);
	$changed = $good;
	$changed[200000] = chr(ord($changed[200000]) ^ 1);
	$sums    = [];

	foreach (['sha256', 'sha384', 'sha512'] as $algorithm)
	{
		$sums[$algorithm] = hash($algorithm, $good);
	}

	$oneWrong = ['sha512' => str_repeat('0', 128)] + $sums;

	// What happens between the first and the last request, so that the hashes cannot be read at the end.
	$unreadable = fn(string $source) => fn() => unlink(ROOT . ($source === 'tuf' ? '/pnptc/tuf/timestamp.json' : '/pnptc/core-sums.xml'));
	$noRecord   = fn() => fn() => sql("DELETE FROM #__updates WHERE extension_id = $eid");

	// label => served file, known sums (null: none the connector can use), expected `check` with TUF and with XML,
	// interruption
	$cases = [
		'correct'                 => [$good, $sums, true, true, null],
		'one byte changed'        => [$changed, $sums, false, false, null],
		'one byte short'          => [substr($good, 0, -1), $sums, false, false, null],
		'one wrong sum'           => [$good, $oneWrong, false, false, null],
		'no sums'                 => [$good, null, false, null, null],
		'metadata unreadable'     => [$good, $sums, false, null, $unreadable],
		'update record gone'      => [$good, $sums, false, null, $noRecord],
	];

	foreach (['tuf', 'xml'] as $source)
	{
		foreach ($cases as $label => [$body, $hashes, $withTuf, $withXml, $interrupt])
		{
			$expected = $source === 'tuf' ? $withTuf : $withXml;
			file_put_contents($served, $body);
			@unlink($local);
			sql("DELETE FROM #__updates WHERE extension_id = $eid");

			if ($source === 'tuf')
			{
				// TUF requires a hash; MD5 is one which is not used.
				$root     = tufRepository(strlen($good), $hashes ?? ['md5' => md5($good)], $url);
				$location = HOST . '/pnptc/tuf/';
				sql("UPDATE #__tuf_metadata SET root = {$quote($root)}, targets = NULL, snapshot = NULL, timestamp = NULL "
					. "WHERE update_site_id = $site");
			}
			else
			{
				xmlFeed($hashes ?? [], $url);
				$location = HOST . '/pnptc/core-sums.xml';
			}

			$type = $source === 'tuf' ? 'tuf' : 'collection';
			sql("UPDATE #__update_sites SET location = '$location', type = '$type', enabled = 1 WHERE update_site_id = $site");
			sql("INSERT INTO #__updates (update_site_id, extension_id, name, description, element, type, folder, client_id, version, "
				. "data, detailsurl, infourl, changelogurl, extra_query) VALUES ($site, $eid, 'Joomla', '', 'joomla', 'file', '', 0, "
				. "'99.0.0', '', '$location', '', '', '')");

			[$attributes, $requests, $early] = downloadCore($admin, $interrupt ? $interrupt($source) : null);

			clearstatcache(true, $local);
			$kept = is_file($local);
			$ok   = !empty($attributes['done']) && empty($attributes['error']) && !$early && $requests >= 3
				&& array_key_exists('check', $attributes) && $attributes['check'] === $expected
				&& ($expected === false ? !$kept : $kept && hash_file('sha256', $local) === hash('sha256', $body));
			check("V4 $source $label", $ok, "$requests requests, check="
				. (array_key_exists('check', $attributes ?? []) ? var_export($attributes['check'], true) : 'absent')
				. ', file ' . ($kept ? 'kept' : 'removed') . ', error=' . var_export($attributes['error'] ?? null, true));
		}
	}

	@unlink($local);
	sql("DELETE FROM #__updates WHERE extension_id = $eid");
	sql("UPDATE #__update_sites SET location = {$quote($original['location'])}, type = {$quote($original['type'])}, "
		. 'enabled = ' . (int) $original['enabled'] . " WHERE update_site_id = $site");

	if ($metadata === null)
	{
		sql("DELETE FROM #__tuf_metadata WHERE update_site_id = $site");

		return;
	}

	sql('UPDATE #__tuf_metadata SET ' . implode(', ', array_map(
			fn($column) => "$column = " . $quote($metadata[$column]), ['root', 'targets', 'snapshot', 'timestamp']
		)) . " WHERE update_site_id = $site");
}
