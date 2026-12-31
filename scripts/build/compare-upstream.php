<?php
// Compares a fork package with the official upstream 1.2.2 package. Every difference needs a rule below
// which explains it exactly; rules which no longer apply are an error too.
// One-time proof of build equivalence with the upstream package. Functional changes of the fork are not listed here.
// Usage: compare-upstream.php <fork.zip> <upstream.zip>

const UPSTREAM_SHA256 = '396dbfa0dae1dfe0a836673f7ac6d594fe10f12723f4fb801c6d7dca97b0b934';

[, $fork, $upstream] = $argv;
hash_file('sha256', $upstream) === UPSTREAM_SHA256 || abortWith('not the official 1.2.2 package');

function abortWith(string $message): never
{
	fwrite(STDERR, "FAIL $message\n");
	exit(1);
}

function entries(string $file, string $prefix = ''): array
{
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::RDONLY) === true || abortWith('unreadable ZIP');
	$result = [];

	for ($i = 0; $i < $zip->numFiles; $i++)
	{
		$name     = $prefix . $zip->getNameIndex($i);
		$contents = $zip->getFromIndex($i);

		if (!str_ends_with($name, '.zip'))
		{
			$result[$name] = $contents;

			continue;
		}

		$temp = tempnam(sys_get_temp_dir(), 'cmp');
		file_put_contents($temp, $contents);
		$result[$name] = null;
		$result += entries($temp, "$name!");
	}

	return $result;
}

$new = entries($fork);
$old = entries($upstream);

preg_match('#<version>([^<]+)</version>\s#', $new['pkg_panopticon.xml'], $v);
preg_match('#<creationDate>([^<]+)</creationDate>#', $new['pkg_panopticon.xml'], $d);
[$version, $date] = [$v[1], $d[1]];

$manifest  = fn(string $s) => preg_replace(
	['#<version>1\.2\.2</version>#', '#<creationDate>2026-12-08</creationDate>#'],
	["<version>$version</version>", "<creationDate>$date</creationDate>"], $s
);
$suffix    = fn(string $s) => preg_replace('#(Composer(?:Autoloader|Static)Init)[0-9a-f]{32}#', '$1X', $s);
$composer  = 'com_panopticon.zip!backend/vendor/';
$numeric   = explode('-', $version)[0];

// path => [reason, normalise upstream, normalise fork]
$rules = [];

foreach (['com_panopticon.zip!panopticon.xml', 'com_panopticon.zip!backend/panopticon.xml', 'plg_console_panopticon.zip!panopticon.xml',
	'plg_system_panopticon.zip!panopticon.xml', 'plg_webservices_panopticon.zip!panopticon.xml'] as $path)
{
	$rules[$path] = ['fork version and build date', $manifest, fn($s) => $s];
}

$rules['pkg_panopticon.xml'] = [
	'fork version, build date, upstream update server removed',
	fn($s) => preg_replace('#\n    <updateservers>.*?</updateservers>\n#s', '', $manifest($s)),
	fn($s) => $s,
];
$rules['com_panopticon.zip!backend/version.php'] = [
	'fork version and build date',
	fn($s) => str_replace(["'1.2.2'", "'2026-12-08'"], ["'$version'", "'$date'"], $s),
	fn($s) => $s,
];

foreach (['autoload.php', 'composer/autoload_real.php', 'composer/autoload_static.php'] as $file)
{
	$rules[$composer . $file] = ['autoloader class suffix (upstream: from a local vendor directory; here: derived by Composer)', $suffix, $suffix];
}

$rules[$composer . 'composer/installed.php'] = [
	'Composer root package metadata (upstream: dev-main and a Git reference; here: numeric version, no Git directory)',
	fn($s) => str_replace(
		["'pretty_version' => 'dev-main'", "'version' => 'dev-main'", "'reference' => '3db3e48aa7c38b01398875fa5777d01cf114134c'"],
		["'pretty_version' => '$numeric'", "'version' => '$numeric.0'", "'reference' => null"], $s
	),
	fn($s) => $s,
];

// Entries which only exist upstream.
$dropped = [$composer . 'bin/' => 'empty directory entry left over from the upstream working copy'];

$problems = [];
$used     = [];

foreach (array_diff_key($old, $new) as $path => $unused)
{
	if (isset($dropped[$path]))
	{
		$used[$path] = true;
		echo "DEVIATION only upstream: $path: $dropped[$path]\n";

		continue;
	}

	$problems[] = "missing: $path";
}

foreach (array_diff_key($new, $old) as $path => $unused)
{
	$problems[] = "additional: $path";
}

foreach (array_intersect_key($new, $old) as $path => $contents)
{
	if ($contents === $old[$path])
	{
		continue;
	}

	if (!isset($rules[$path]) || $rules[$path][1]($old[$path]) !== $rules[$path][2]($contents))
	{
		$problems[] = "unexplained difference: $path";

		continue;
	}

	$used[$path] = true;
	echo "DEVIATION content: $path: {$rules[$path][0]}\n";
}

foreach (array_diff_key($rules + $dropped, $used) as $path => $unused)
{
	$problems[] = "stale rule: $path";
}

foreach ($problems as $problem)
{
	echo "FAIL $problem\n";
}

printf("%d entries here, %d upstream, %d explained deviations, %d problem(s)\n", count($new), count($old), count($used), count($problems));
exit($problems ? 1 : 0);
