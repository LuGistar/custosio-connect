<?php
/*
 * Lab only: the update server of the channel checks, run by run.sh in its own container on the internal network.
 *
 * GET /connector/<feed>       feeds of the selected set
 * GET github.com/pnptc-owner/pnptc-repo/releases/download/<tag>/<package>
 *                             302 to the asset host, as GitHub answers
 * GET release-assets.githubusercontent.com/github-production-release-asset/<id>
 *                             the package; the file name is only in Content-Disposition
 * GET /_control?set=&mode=    select the feed set; mode ok, tamper or truncate affects package downloads; clears the log
 * GET /_log                   one "<host> <path> <status>" line per request since the last /_control; for a served
 *                             asset the path is "asset:<package>"
 */

const SRV = '/tmp/srv';

$context = stream_context_create(['ssl' => ['local_cert' => '/tmp/updates.pem']]);
$server  = stream_socket_server('ssl://0.0.0.0:443', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
$server || exit("cannot listen: $error\n");

$set = $mode = '';
$log = [];

while (true)
{
	// A failed handshake only raises a warning.
	$client = @stream_socket_accept($server, 3600, $peer);

	if (!$client)
	{
		continue;
	}

	stream_set_timeout($client, 10);
	$request = explode(' ', (string) fgets($client));
	$host    = '';

	while (($line = fgets($client)) !== false && trim($line) !== '')
	{
		stripos($line, 'Host:') === 0 && $host = strtolower(trim(substr($line, 5)));
	}

	$path   = parse_url($request[1] ?? '', PHP_URL_PATH) ?: '/';
	$status  = 200;
	$body    = '';
	$headers = $logged = '';

	if ($path === '/_control')
	{
		parse_str((string) parse_url($request[1], PHP_URL_QUERY), $query);
		$set  = basename($query['set'] ?? '');
		$mode = $query['mode'] ?? 'ok';
		$log  = [];
		$body = "set $set mode $mode\n";
	}
	elseif ($path === '/_log')
	{
		$body = implode('', $log);
	}
	else
	{
		$name   = basename($path);
		$logged = $path;

		if ($host === 'github.com'
			&& preg_match('#^/pnptc-owner/pnptc-repo/releases/download/[\w.-]+/pkg_panopticon-[\w.-]+\.zip$#D', $path)
			&& is_file(SRV . "/pkgs/$name"))
		{
			$status  = 302;
			$headers = 'Location: https://release-assets.githubusercontent.com/github-production-release-asset/'
				. bin2hex($name) . "?sp=r\r\n";
		}
		elseif ($host === 'release-assets.githubusercontent.com'
			&& preg_match('#^/github-production-release-asset/((?:[0-9a-f]{2})+)$#D', $path, $match)
			&& is_file(SRV . '/pkgs/' . basename(hex2bin($match[1]))))
		{
			$name    = basename(hex2bin($match[1]));
			$logged  = "asset:$name";
			$headers = "Content-Disposition: attachment; filename=$name\r\n";
			$body    = file_get_contents(SRV . "/pkgs/$name");

			// Still a valid, installable package; only its checksums differ.
			if ($mode === 'tamper')
			{
				copy(SRV . "/pkgs/$name", '/tmp/tampered.zip');
				$zip = new ZipArchive();
				$zip->open('/tmp/tampered.zip');
				$zip->addFromString('pnptc-tampered.txt', 'tampered');
				$zip->close();
				$body = file_get_contents('/tmp/tampered.zip');
			}
		}
		elseif ($host === 'updates.test' && str_ends_with($name, '.xml') && $path === "/connector/$name"
			&& is_file(SRV . "/feeds/$set/$name"))
		{
			$body = file_get_contents(SRV . "/feeds/$set/$name");
		}
		else
		{
			$status = 404;
		}

		$log[] = "$host $logged $status\n";
	}

	$send = $body;

	// Announce the whole file, send half of it and close the connection.
	$truncate = $mode === 'truncate' && str_starts_with($logged, 'asset:');

	if ($truncate)
	{
		$send                 = substr($body, 0, intdiv(strlen($body), 2));
		$log[count($log) - 1] = "$host $logged $status truncated\n";
	}

	$head = "HTTP/1.1 $status X\r\nContent-Type: application/octet-stream\r\nContent-Length: " . strlen($body)
		. "\r\n{$headers}Connection: close\r\n\r\n";
	$data = $head . (($request[0] ?? '') === 'HEAD' ? '' : $send);

	for ($sent = 0; $sent < strlen($data); $sent += $written)
	{
		$written = @fwrite($client, substr($data, $sent, 65536));

		if (!$written)
		{
			break;
		}
	}

	fclose($client);
}
