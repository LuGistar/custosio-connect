<?php
// Compares a candidate package with a fresh rebuild of the same commit and checks every version location.
// Usage: verify-zip.php <candidate.zip> <rebuilt.zip> <version> [<feed base>]

require __DIR__ . '/feed.php';

[, $candidate, $rebuilt, $version] = $argv;
$feedBase = $argv[4] ?? '';
$problems = [];

$actual   = packageEntries(file_get_contents($candidate), '', $problems);
$expected = packageEntries(file_get_contents($rebuilt), '', $problems);

$manifest  = '#<version>([^<]*)</version>#';
$locations = [
	'pkg_panopticon.xml'                                => $manifest,
	'com_panopticon.zip!panopticon.xml'                 => $manifest,
	'com_panopticon.zip!backend/panopticon.xml'         => $manifest,
	'com_panopticon.zip!backend/version.php'            => "#AKEEBA_PANOPTICON_VERSION\s*=\s*'([^']*)'#",
	'plg_console_panopticon.zip!panopticon.xml'         => $manifest,
	'plg_system_panopticon.zip!panopticon.xml'          => $manifest,
	'plg_webservices_panopticon.zip!panopticon.xml'     => $manifest,
];

foreach ($locations as $path => $pattern)
{
	preg_match_all($pattern, $actual[$path] ?? '', $matches);

	if ($matches[1] !== [$version])
	{
		$problems[] = "wrong version: $path has " . json_encode($matches[1]) . ", expected $version";
	}
}

// The update server is derived here independently of the build: a wrong rule there would pass the rebuild comparison.
$feed = str_contains($version, '-fork.') ? null : $feedBase . (str_contains($version, '-') ? '/beta.xml' : '/stable.xml');

$problems = [...$problems, ...updateServerProblems($actual, $feed)];

// Licence and notice files. The rebuild comparison alone would not notice a build which forgets one of them.
foreach (['LICENSE.txt', 'NOTICE.md', 'com_panopticon.zip!backend/vendor/composer/LICENSE'] as $path)
{
	if (($actual[$path] ?? '') === '')
	{
		$problems[] = "required file missing: $path";
	}
}

foreach (array_diff_key($expected, $actual) as $path => $unused)
{
	$problems[] = "missing: $path";
}

foreach (array_diff_key($actual, $expected) as $path => $unused)
{
	$problems[] = "additional: $path";
}

foreach (array_intersect_key($actual, $expected) as $path => $contents)
{
	// Nested ZIPs are reported through their entries.
	if (!str_ends_with($path, '.zip') && $contents !== $expected[$path])
	{
		$problems[] = "changed: $path";
	}
}

if (hash_file('sha256', $candidate) !== hash_file('sha256', $rebuilt))
{
	$problems[] = 'bytes differ from a rebuild of the commit';
}

foreach ($problems as $problem)
{
	echo "FAIL $problem\n";
}

if (!$problems)
{
	echo 'ok ' . count($actual) . " entries, version $version, identical to a rebuild\n";
}

exit($problems ? 1 : 0);
