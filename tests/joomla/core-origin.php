<?php
/*
 * Checks which update site core update information is read from. Loaded by check.php; local web server, harmless
 * packages.
 */

const ORIGIN_VERSION = '99.0.0';
const OTHER_VERSION  = '99.5.0';
const OTHER_PACKAGE  = 'pnptc-other-core.zip';

function originEntry(string $element, string $type, string $folder, string $version, string $file): string
{
	$path = ROOT . "/pnptc/origin/$file";

	return "<update><name>$element</name><element>$element</element><type>$type</type>"
		. ($folder ? "<folder>$folder</folder>" : '') . "<client>site</client><version>$version</version><downloads>"
		. '<downloadurl type="full" format="zip">' . HOST . "/pnptc/origin/$file</downloadurl></downloads>"
		. '<sha256>' . hash_file('sha256', $path) . '</sha256><tags><tag>stable</tag></tags>'
		. '<targetplatform name="joomla" version="[456]\..*"/></update>';
}

/** Points the core update site at the genuine source of this run: none, an XML collection or a TUF repository. */
function originSource(int $site, string $source, string $current): void
{
	$genuine = ROOT . '/pnptc/origin/' . CORE_PACKAGE;

	if ($source === 'tuf')
	{
		$sums = ['sha256' => hash_file('sha256', $genuine), 'sha512' => hash_file('sha512', $genuine)];
		// The update check through the TUF adapter needs more of the target than a download does.
		$root = tufRepository(filesize($genuine), $sums, HOST . '/pnptc/origin/' . CORE_PACKAGE, [
			'client'  => 'site', 'description' => 'pnptc', 'php_minimum' => '8.1.0',
			'channel' => (int) $current . '.x', 'supported_databases' => ['mariadb' => '10.4'],
		]);
		sql("UPDATE #__tuf_metadata SET root = '" . addslashes($root) . "', targets = NULL, snapshot = NULL, "
			. "timestamp = NULL WHERE update_site_id = $site");
		sql("UPDATE #__update_sites SET type = 'tuf', location = '" . HOST . "/pnptc/tuf/' WHERE update_site_id = $site");

		return;
	}

	$list = '';

	if ($source === 'xml')
	{
		file_put_contents(ROOT . '/pnptc/origin/core.xml', '<?xml version="1.0"?><updates>'
			. originEntry('joomla', 'file', '', ORIGIN_VERSION, CORE_PACKAGE) . '</updates>');
		$list = '<extension name="Joomla" element="joomla" type="file" client="site" version="' . ORIGIN_VERSION
			. '" targetplatformversion="[456]\..*" detailsurl="' . HOST . '/pnptc/origin/core.xml"/>';
	}

	file_put_contents(ROOT . '/pnptc/origin/list.xml', "<?xml version=\"1.0\"?><extensionset>$list</extensionset>");
	sql("UPDATE #__update_sites SET type = 'collection', location = '" . HOST . "/pnptc/origin/list.xml' "
		. "WHERE update_site_id = $site");
}

/**
 * Fills `#__updates` anew. With $otherFirst the other site is asked while the core update site is switched off.
 *
 * @return  bool  Is there a core record from another update site?
 */
function originState(string $admin, int $eid, int $site, bool $otherFirst): bool
{
	foreach (glob(tmpPath() . '/*.zip') as $file)
	{
		unlink($file);
	}

	@unlink(ROOT . '/administrator/components/com_joomlaupdate/update.php');
	sql('DELETE FROM #__updates');
	sql('UPDATE #__update_sites SET last_check_timestamp = 0, enabled = 1');
	sql("UPDATE #__update_sites SET enabled = " . ($otherFirst ? 0 : 1) . " WHERE update_site_id = $site");
	http('POST', 'v1/panopticon/updates', $admin);
	sql("UPDATE #__update_sites SET enabled = 1 WHERE update_site_id = $site");

	// Counts core records of other update sites.
	return (int) value("SELECT COUNT(*) FROM #__updates WHERE element = 'joomla' AND type = 'file' "
		. "AND update_site_id <> $site") > 0;
}

function coreOrigin(string $admin): void
{
	$eid      = (int) value("SELECT extension_id FROM #__extensions WHERE type = 'file' AND element = 'joomla'");
	$site     = (int) value("SELECT update_site_id FROM #__update_sites_extensions WHERE extension_id = $eid");
	$original = sql("SELECT location, type, enabled FROM #__update_sites WHERE update_site_id = $site")[0];
	$metadata = sql("SELECT * FROM #__tuf_metadata WHERE update_site_id = $site")[0] ?? null;
	$quote    = fn(?string $text): string => $text === null ? 'NULL' : "'" . addslashes($text) . "'";
	$marker   = ROOT . '/pnptc-origin-marker.txt';
	$current  = http('GET', 'v1/panopticon/core/update', $admin)['json']['data']['attributes']['current'] ?? '';
	$metadata === null && sql("INSERT INTO #__tuf_metadata (update_site_id, root) VALUES ($site, '')");
	@mkdir(ROOT . '/pnptc/origin', 0755, true);

	zip(ROOT . '/pnptc/origin/' . CORE_PACKAGE, ['pnptc-genuine.bin' => random_bytes(200000)]);
	zip(ROOT . '/pnptc/origin/' . OTHER_PACKAGE, [
		'pnptc-origin-marker.txt' => 'other',
		'pnptcorigin.xml'         => '<?xml version="1.0"?><extension type="file" method="upgrade"><name>pnptcorigin</name>'
			. '<version>1.0.0</version><fileset><files><file>pnptc-origin-marker.txt</file></files></fileset></extension>',
	]);

	// Two test extensions with their own update sites.
	foreach (['pnptcorigin', 'pnptcplain'] as $element)
	{
		dummyPlugin($element, '1.0.0');
		updateFeed($element, '1.0.0');
		cli('extension:install', '--path=' . ROOT . "/pnptc/$element-1.0.0.zip", '--no-interaction');
	}

	updateFeed('pnptcplain', '2.0.0');
	file_put_contents(ROOT . '/pnptc/pnptcorigin.xml', '<?xml version="1.0"?><updates>'
		. originEntry('joomla', 'file', '', OTHER_VERSION, OTHER_PACKAGE) . '</updates>');
	$plain = (int) value("SELECT extension_id FROM #__extensions WHERE element = 'pnptcplain'");

	$cases = [
		'no genuine update' => ['none', false],
		'XML, core first'   => ['xml', false],
		'XML, other first'  => ['xml', true],
		'TUF, core first'   => ['tuf', false],
		'TUF, other first'  => ['tuf', true],
	];

	foreach ($cases as $label => [$source, $otherFirst])
	{
		$genuine = $source === 'none' ? null : ORIGIN_VERSION;
		$package = $source === 'none' ? null : CORE_PACKAGE;
		$latest  = $genuine ?? $current;
		$state   = function () use ($admin, $eid, $site, $source, $otherFirst, $label, $marker, $current) {
			@unlink($marker);
			originSource($site, $source, $current);
			// Precondition: both kinds of records exist.
			originState($admin, $eid, $site, $otherFirst) || report('FAIL', "origin $label precondition");

			// And without a genuine record from the core update site, the genuine source would not work at all.
			if ($source !== 'none' && !$otherFirst && !value("SELECT COUNT(*) FROM #__updates WHERE update_site_id = $site"))
			{
				report('FAIL', "origin $label genuine record");
			}
		};
		$foreign = fn() => is_file(tmpPath() . '/' . OTHER_PACKAGE);

		$state();
		$response = http('GET', 'v1/panopticon/extensions?page[limit]=10000&protected=-1', $admin);
		$items    = array_column(array_column($response['json']['data'] ?? [], 'attributes'), 'new_version', 'extension_id');
		check("origin $label extension list", array_key_exists($eid, $items) && $items[$eid] === $genuine
			&& ($items[$plain] ?? null) === '2.0.0', 'core=' . var_export($items[$eid] ?? null, true)
			. ' plugin=' . var_export($items[$plain] ?? null, true));

		foreach (['' => 'status', '?force=1' => 'forced status'] as $query => $name)
		{
			$state();
			$info = http('GET', "v1/panopticon/core/update$query", $admin)['json']['data']['attributes'] ?? [];
			check("origin $label $name", ($info['latest'] ?? null) === $latest && ($info['needsUpdate'] ?? null) === ($genuine !== null),
				'latest=' . var_export($info['latest'] ?? null, true));
		}

		$state();
		[$attributes] = downloadCore($admin);
		check("origin $label chunked download", !$foreign() && ($package === null
				? empty($attributes['basename']) && !empty($attributes['error'])
				: ($attributes['basename'] ?? null) === $package && ($attributes['check'] ?? null) === true),
			'basename=' . var_export($attributes['basename'] ?? null, true) . ' check=' . var_export($attributes['check'] ?? null, true));

		$state();
		$response = http('POST', 'v1/panopticon/core/update/download', $admin);
		$basename = $response['json']['data']['attributes']['basename'] ?? null;
		check("origin $label single download", !$foreign() && ($package === null ? empty($basename) : $basename === $package),
			'HTTP ' . $response['status'] . ' basename=' . var_export($basename, true));

		$state();
		$response = http('POST', 'v1/panopticon/core/update/activate', $admin);
		$file     = $response['json']['data']['attributes']['file'] ?? null;
		check("origin $label activation", $package === null ? $response['status'] >= 400 && $file === null : $file === $package,
			'HTTP ' . $response['status'] . ' file=' . var_export($file, true));

		$state();
		$response = http('POST', 'v1/panopticon/update', $admin, ['eid' => [$eid]]);
		check("origin $label update by extension ID", !is_file($marker) && !$foreign(), 'HTTP ' . $response['status']);
	}

	foreach (['pnptcorigin', 'pnptcplain'] as $element)
	{
		$id = (int) value("SELECT extension_id FROM #__extensions WHERE element = '$element'");
		cli('extension:remove', (string) $id, '--no-interaction');
	}

	@unlink($marker);
	@unlink(ROOT . '/administrator/components/com_joomlaupdate/update.php');
	sql('DELETE FROM #__updates');
	sql("UPDATE #__update_sites SET location = {$quote($original['location'])}, type = {$quote($original['type'])}, "
		. 'enabled = ' . (int) $original['enabled'] . ", last_check_timestamp = 0 WHERE update_site_id = $site");

	if ($metadata === null)
	{
		sql("DELETE FROM #__tuf_metadata WHERE update_site_id = $site");

		return;
	}

	sql('UPDATE #__tuf_metadata SET ' . implode(', ', array_map(
			fn($column) => "$column = " . $quote($metadata[$column]), ['root', 'targets', 'snapshot', 'timestamp']
		)) . " WHERE update_site_id = $site");
}
