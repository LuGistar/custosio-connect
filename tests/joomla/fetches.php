<?php
/*
 * How often does one request for the extension list ask an update server? Loaded by check.php.
 */

/** Requests for the feed of the test plugin, as logged by the lab's HTTPS host. */
function feedRequests(): int
{
	return substr_count((string) @file_get_contents('/tmp/pnptc-tls.log'), '/pnptc/pnptcurl.xml');
}

function feedFetches(string $admin): void
{
	$site     = (int) value("SELECT update_site_id FROM #__update_sites WHERE location LIKE '%/pnptc/pnptcurl.xml'");
	$location = value("SELECT location FROM #__update_sites WHERE update_site_id = $site");
	sql("UPDATE #__update_sites SET location = 'https://sums.test/pnptc/pnptcurl.xml', enabled = 1 WHERE update_site_id = $site");

	foreach ([
		         'default'               => 'page[limit]=10000',
		         'forced'                => 'page[limit]=10000&force=1',
		         'second page'           => 'page[offset]=1&page[limit]=2',
		         'forced, second page'   => 'page[offset]=1&page[limit]=2&force=1',
	         ] as $label => $query)
	{
		sql("UPDATE #__update_sites SET last_check_timestamp = 0, enabled = 1 WHERE update_site_id = $site");
		$before   = feedRequests();
		$response = http('GET', "v1/panopticon/extensions?$query", $admin);
		$requests = feedRequests() - $before;
		check("V1 one feed request per list request [$label]", $response['status'] === 200 && $requests === 1,
			"HTTP {$response['status']}, $requests feed request(s)");
	}

	sql("UPDATE #__update_sites SET location = '$location' WHERE update_site_id = $site");
}
