<?php
// Writes beta.xml and, if a stable package is given, stable.xml from built packages and their build-info.
// Usage: feed-generate.php <output dir> <template> <feed base> <release|test> <php minimum|""> <download base> <package.zip>...

require __DIR__ . '/feed.php';

function fail(string $message): never
{
	fwrite(STDERR, "feed-generate: $message\n");
	exit(1);
}

$argv = array_slice($argv, 1);
count($argv) >= 7 || fail('no package given');
[$out, $template, $base, $mode, $phpMinimum, $download] = array_splice($argv, 0, 6);
in_array($mode, ['release', 'test'], true) || fail("unknown build mode: $mode");
$phpMinimum === '' || preg_match('/^\d+\.\d+\.\d+$/D', $phpMinimum) || fail('the PHP minimum must be x.y.z');

preg_match('#<update>.*</update>\n#s', str_replace("\r\n", "\n", file_get_contents($template)), $match) === 1
|| fail('no <update> in the template');
$entry    = $match[0];
$packages = [];

try
{
	feedBase($base, $mode === 'test');
	$download = downloadBase($download, $mode === 'test');

	foreach ($argv as $package)
	{
		$name = basename($package);
		preg_match('/^pkg_panopticon-(.+)\.zip$/D', $name, $parts) === 1 || fail("unexpected package name: $name");
		$version = $parts[1];
		$channel = feedChannel($version) ?? fail("a test version must not be offered: $version");

		$info  = @file(substr($package, 0, -4) . '.build-info.txt', FILE_IGNORE_NEW_LINES) ?: fail("build-info missing: $name");
		$lines = ["file: $name", 'sha256: ' . hash_file('sha256', $package), "version: $version", "feed_base: $base"];

		foreach ($lines as $line)
		{
			in_array($line, $info, true) || fail("build-info of $name does not say '$line'");
		}

		$mode === 'test' || in_array('build: release', $info, true) || fail("test build in a release feed: $name");

		$problems = [];
		$entries  = packageEntries(file_get_contents($package), '', $problems);
		str_contains($entries['pkg_panopticon.xml'] ?? '', "<version>$version</version>") || fail("manifest version differs: $name");
		$problems = [...$problems, ...updateServerProblems($entries, "$base/$channel.xml")];
		$problems === [] || fail("$name: " . implode('; ', $problems));

		isset($packages[$channel]) && fail("more than one $channel package");
		$packages[$channel] = [$version, $package];
	}
}
catch (InvalidArgumentException $e)
{
	fail($e->getMessage());
}

$build = function (string $version, string $package, bool $stableTag) use ($entry, $download, $phpMinimum): string {
	return strtr($entry, [
		"##TAGS##\n"        => $stableTag ? "    <tags>\n        <tag>stable</tag>\n    </tags>\n" : '',
		"##PHP_MINIMUM##\n" => $phpMinimum === '' ? '' : "    <php_minimum>$phpMinimum</php_minimum>\n",
		'##VERSION##'       => $version,
		'##DOWNLOAD_URL##'  => downloadUrl($download, $version),
		'##SHA256##'        => hash_file('sha256', $package),
		'##SHA384##'        => hash_file('sha384', $package),
		'##SHA512##'        => hash_file('sha512', $package),
	]);
};

// beta.xml carries the prerelease and the stable release, without tags; stable.xml only the stable release.
$feeds = ['beta.xml' => ''];

foreach (['beta', 'stable'] as $channel)
{
	isset($packages[$channel]) && $feeds['beta.xml'] .= $build($packages[$channel][0], $packages[$channel][1], false);
}

isset($packages['stable']) && $feeds['stable.xml'] = $build($packages['stable'][0], $packages['stable'][1], true);

foreach ($feeds as $file => $updates)
{
	file_put_contents("$out/$file", "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<updates>\n$updates</updates>\n")
	|| fail("cannot write $file");
}
