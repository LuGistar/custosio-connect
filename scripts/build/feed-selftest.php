<?php
// Generates feeds from synthetic packages, then requires generator and check to reject each manipulation.
// Usage: feed-selftest.php <template>

require __DIR__ . '/feed.php';

[, $template] = $argv;

const BASE     = 'https://updates.panopticon-fork.org/connector';
const DOWNLOAD = 'https://github.com/panopticon-fork/connector/releases/download/v{version}';

function directory(): string
{
	$dir = tempnam(sys_get_temp_dir(), 'feed');
	unlink($dir);
	mkdir($dir);

	return $dir;
}

/**
 * A copy of the feed scripts with the given approved feed base and download repository; the shipped values are not
 * relied on.
 */
function scripts(string $approved, string $repository = 'panopticon-fork/connector'): string
{
	$dir = directory();

	foreach (['feed.php', 'feed-generate.php', 'feed-check.php'] as $file)
	{
		copy(__DIR__ . "/$file", "$dir/$file");
	}

	$count = 0;
	$code  = preg_replace('/^const APPROVED_FEED_BASE = .*$/m', "const APPROVED_FEED_BASE = '$approved';",
		file_get_contents("$dir/feed.php"), -1, $count);
	$count === 1 || exit(2);
	$code = preg_replace('/^const APPROVED_DOWNLOAD_REPOSITORY = .*$/m', "const APPROVED_DOWNLOAD_REPOSITORY = '$repository';", $code, -1, $count);
	$count === 1 && file_put_contents("$dir/feed.php", $code) || exit(2);

	return $dir;
}

/**
 * A package which only has what the generator reads, with its build-info.
 *
 * @param   string|null  $servers  Content of the package manifest instead of the one update server it should declare.
 * @param   string|null  $nested   Manifest of a nested package, if any.
 */
function package(string $version, string $base = BASE, string $mode = 'release', ?string $channel = null,
	?string $servers = null, ?string $nested = null): string
{
	$channel ??= str_contains($version, '-') ? 'beta' : 'stable';
	$file = directory() . "/pkg_panopticon-$version.zip";
	$zip  = new ZipArchive();
	$zip->open($file, ZipArchive::CREATE) === true || exit(2);
	$zip->addFromString(
		'pkg_panopticon.xml', "<extension><version>$version</version>\n" . ($servers ?? serverLine("$base/$channel.xml")) . "\n</extension>"
	);

	if ($nested !== null)
	{
		$inner = directory() . '/inner.zip';
		$other = new ZipArchive();
		$other->open($inner, ZipArchive::CREATE) === true || exit(2);
		$other->addFromString('panopticon.xml', "<extension>$nested</extension>");
		$other->close() || exit(2);
		$zip->addFile($inner, 'plg_system_panopticon.zip');
	}

	$zip->close() || exit(2);
	file_put_contents(
		substr($file, 0, -4) . '.build-info.txt',
		'file: ' . basename($file) . "\nsha256: " . hash_file('sha256', $file)
		. "\nversion: $version\nfeed_base: $base\nbuild: $mode\n"
	);

	return $file;
}

function run(string $script, array $args, ?string $scripts = null): array
{
	global $approved;

	$output = [];
	exec('php ' . escapeshellarg(($scripts ?? $approved) . "/$script") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $status);

	return [$status, implode("\n", $output)];
}

$cases  = 0;
$failed = 0;

function expect(string $label, array $result, ?string $message): void
{
	global $cases, $failed;

	[$status, $output] = $result;
	$ok = $message === null ? $status === 0 : $status === 1 && str_contains($output, $message);
	$cases++;
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'ok   ' : 'BAD  ') . "$label (exit $status)\n";
	$ok || print("$output\n");
}

$approved = scripts(BASE);

// The order in which installed sites see the versions. Joomla compares them with version_compare().
$order = ['1.2.2', '1.2.3-fork.1', '1.2.3-fork.10', '1.3.0-beta.1', '1.3.0-beta.2', '1.3.0-beta.10', '1.3.0-rc.1', '1.3.0'];

foreach ($order as $low => $older)
{
	foreach (array_slice($order, $low + 1) as $newer)
	{
		expect("$older < $newer", [version_compare($older, $newer, '<') && version_compare($newer, $older, '>') ? 0 : 1, ''], null);
	}
}

expect('the shipped feed base passes the rules of a release build',
	[feedBase(APPROVED_FEED_BASE, false) === APPROVED_FEED_BASE ? 0 : 1, ''], null);

$beta   = package('1.3.0-beta.1');
$stable = package('1.3.0');
$generate = function (array $packages, string $base = BASE, string $mode = 'release', string $php = '', ?string $scripts = null,
	string $download = DOWNLOAD) use ($template): array {
	$dir = directory();

	return [run('feed-generate.php', [$dir, $template, $base, $mode, $php, $download, ...$packages], $scripts), $dir];
};

// Generator.
[$result, $betaOnly] = $generate([$beta]);
expect('generate from a beta', $result, null);
expect('a beta writes no stable.xml', [file_exists("$betaOnly/stable.xml") ? 1 : 0, ''], null);
expect('check of the beta feed', run('feed-check.php', [$betaOnly, BASE, 'release', '', DOWNLOAD, $beta]), null);
[$result, $good] = $generate([$stable, $beta]);
expect('generate from beta and stable', $result, null);
expect('check of both feeds', run('feed-check.php', [$good, BASE, 'release', '', DOWNLOAD, $stable, $beta]), null);
[$result, $again] = $generate([$beta, $stable]);
expect('generation is deterministic', [
	file_get_contents("$good/beta.xml") === file_get_contents("$again/beta.xml")
	&& file_get_contents("$good/stable.xml") === file_get_contents("$again/stable.xml") ? 0 : 1, ''], null);
[$result, $withPhp] = $generate([$beta], BASE, 'release', '8.3.0');
expect('generate with a PHP minimum', $result, null);
expect('check with a PHP minimum', run('feed-check.php', [$withPhp, BASE, 'release', '8.3.0', DOWNLOAD, $beta]), null);
expect('unproven PHP minimum', run('feed-check.php', [$withPhp, BASE, 'release', '', DOWNLOAD, $beta]), 'unexpected element php_minimum');

$placeholder = 'https://UPDATES.EXAMPLE/connector';
$testPackage = package('1.3.0-beta.1', $placeholder, 'test');
expect('placeholder refused in a release', $generate([$testPackage], $placeholder)[0], 'only allowed with --test-build');
expect('placeholder accepted in a test build', $generate([$testPackage], $placeholder, 'test')[0], null);
expect('test build refused in a release', $generate([package('1.3.0-beta.1', BASE, 'test')])[0], 'test build in a release feed');
expect('HTTP base refused', $generate([$beta], 'http://updates.panopticon-fork.org/connector')[0], 'plain HTTPS directory URL');
expect('package of another base refused', $generate([package('1.3.0-beta.1', "$placeholder", 'release')])[0], "does not say 'feed_base:");
expect('package of the wrong channel refused', $generate([package('1.3.0-beta.1', BASE, 'release', 'stable')])[0], 'wrong update server');
expect('test version refused', $generate([package('1.2.3-fork.9')])[0], 'a test version must not be offered');
expect('two betas refused', $generate([$beta, package('1.3.0-rc.1')])[0], 'more than one beta package');

// The approved feed base and the version floor.
$other = 'https://updates.other-fork.org/connector';
expect('another real base refused in a release', $generate([package('1.3.0-beta.1', $other)], $other)[0], 'only takes the approved feed base');
expect('another real base accepted in a test build', $generate([package('1.3.0-beta.1', $other, 'test')], $other, 'test')[0], null);
$testBase = 'a test build must not use the approved feed base';
expect('approved base refused by a test generation', $generate([package('1.3.0-beta.1', BASE, 'test')], BASE, 'test')[0], $testBase);
expect('approved base refused by a test check', run('feed-check.php', [$good, BASE, 'test', '', DOWNLOAD, $beta]), $testBase);
$invalid    = 'https://updates.invalid/connector';
$unapproved = scripts($invalid);
expect('approved placeholder refused in a release',
	$generate([package('1.3.0-beta.1', $invalid)], $invalid, 'release', '', $unapproved)[0], 'only allowed with --test-build');
expect('nothing else is approved then', $generate([$beta], BASE, 'release', '', $unapproved)[0], 'only takes the approved feed base');

foreach (['1.2.2', '1.2.2-rc.1', '1.2.0-beta.1', '1.0.0'] as $old)
{
	$oldPackage = package($old);
	expect("$old refused by the generator", $generate([$oldPackage])[0], 'must be greater than 1.2.2');
	expect("$old refused by the check", run('feed-check.php', [$good, BASE, 'release', '', DOWNLOAD, $oldPackage]), 'must be greater than 1.2.2');
}

expect('1.2.3-beta.1 is above the floor', $generate([package('1.2.3-beta.1')])[0], null);

// Check: every manipulation of good feeds.
$sum = fn(string $algorithm, string $package): string
	=> "<$algorithm>" . hash_file($algorithm, $package) . "</$algorithm>";
$betaEntry = function () use ($good): string {
	preg_match('#<update>.*?</update>\n#s', file_get_contents("$good/beta.xml"), $match);

	return $match[0];
};
$mutations = [
	'missing sha256'               => ['beta.xml', $sum('sha256', $beta), '', 'needs exactly one sha256'],
	'missing sha384'               => ['beta.xml', $sum('sha384', $beta), '', 'needs exactly one sha384'],
	'missing sha512'               => ['stable.xml', $sum('sha512', $stable), '', 'needs exactly one sha512'],
	'duplicate sha256'             => ['beta.xml', $sum('sha256', $beta), str_repeat($sum('sha256', $beta), 2), 'needs exactly one sha256'],
	'wrong sha256'                 => ['beta.xml', hash_file('sha256', $beta), str_repeat('0', 64), '1.3.0-beta.1: wrong sha256'],
	'wrong sha384'                 => ['beta.xml', hash_file('sha384', $beta), str_repeat('0', 96), '1.3.0-beta.1: wrong sha384'],
	'wrong sha512'                 => ['stable.xml', hash_file('sha512', $stable), str_repeat('0', 128), '1.3.0: wrong sha512'],
	'whitespace around a checksum' => ['beta.xml', hash_file('sha256', $beta), hash_file('sha256', $beta) . ' ', '1.3.0-beta.1: wrong sha256'],
	'HTTP download URL'            => ['beta.xml', 'https://', 'http://', 'not HTTPS'],
	'foreign download URL'         => ['stable.xml', 'github.com/panopticon-fork/', 'github.com/other/', 'wrong download URL'],
	'tag of another version'       => ['beta.xml', '/v1.3.0-beta.1/', '/v1.3.0/', 'wrong download URL'],
	'download next to the feed'    => ['stable.xml', 'https://github.com/panopticon-fork/connector/releases/download/v1.3.0/', BASE . '/', 'wrong download URL'],
	'beta in stable.xml'           => ['stable.xml', '</updates>', str_replace('<downloads>', "<tags><tag>stable</tag></tags><downloads>", $betaEntry()) . '</updates>', '1.3.0-beta.1: prerelease in stable.xml'],
	'tag in beta.xml'              => ['beta.xml', '<downloads>', '<tags><tag>beta</tag></tags><downloads>', 'unexpected element tags'],
	'no tag in stable.xml'         => ['stable.xml', "    <tags>\n        <tag>stable</tag>\n    </tags>\n", '', 'needs exactly one tags'],
	'wrong tag in stable.xml'      => ['stable.xml', '<tag>stable</tag>', '<tag>beta</tag>', 'the only tag must be stable'],
	'wider targetplatform'         => ['beta.xml', '(5\.4|6\.2)', '5\.4|6\.2', 'wrong targetplatform'],
	'additional md5'               => ['beta.xml', '<sha256>', '<md5>0</md5><sha256>', 'unexpected element md5'],
	'unresolved token'             => ['beta.xml', '<sha256>', '##PHP_MINIMUM##<sha256>', 'unresolved token'],
	'stable missing in beta.xml'   => ['beta.xml', null, null, '1.3.0 is not offered'],
	'stable.xml missing'           => ['stable.xml', null, false, 'missing feed: stable.xml'],
	'unknown release in the feed'  => ['beta.xml', '<version>1.3.0-beta.1</version>', '<version>1.3.1-beta.1</version>', 'no package for this version'],
];

foreach ($mutations as $label => [$file, $search, $replace, $message])
{
	$dir = directory();
	copy("$good/beta.xml", "$dir/beta.xml");
	copy("$good/stable.xml", "$dir/stable.xml");
	$text = file_get_contents("$dir/$file");

	if ($replace === false)
	{
		unlink("$dir/$file");
	}
	else
	{
		// Without a search text the stable entry is removed.
		$new = $search === null
			? preg_replace('#<update>(?:(?!</update>).)*<version>1\.3\.0</version>.*?</update>\n#s', '', $text)
			: str_replace($search, $replace, $text);
		$new !== $text || exit(2);
		file_put_contents("$dir/$file", $new);
	}

	expect($label, run('feed-check.php', [$dir, BASE, 'release', '', DOWNLOAD, $stable, $beta]), $message);
}

// Packages whose manifests do not declare exactly the one right update server.
$right   = serverLine(BASE . '/beta.xml');
$foreign = serverLine('https://other.example/beta.xml');
// The server element of the foreign declaration, to be put next to the right one.
$inner    = strstr(strstr($foreign, '<server '), '</server>', true) . '</server>';
$packages = [
	'no update server'                => ['', null],
	'a foreign server only'           => [$foreign, null],
	'a second, foreign server block'  => [$right . $foreign, null],
	'a second, foreign server'        => [str_replace('</server>', '</server>' . $inner, $right), null],
	'the right server twice'          => [$right . $right, null],
	'the right server in a comment'   => ["<!-- $right -->", null],
	'the right server and a nested'   => [$right, $foreign],
	'a collection server'             => [str_replace('type="extension" priority', 'type="collection" priority', $right), null],
];

foreach ($packages as $label => [$servers, $nested])
{
	$bad = package('1.3.0-beta.1', BASE, 'release', null, $servers, $nested);
	expect("generator refuses $label", $generate([$bad])[0], 'wrong update server');
	expect("check refuses $label", run('feed-check.php', [$good, BASE, 'release', '', DOWNLOAD, $bad]), 'wrong update server');
}

// The download base: the assets of a GitHub release, nothing else, in release and test builds alike.
$release = 'https://github.com/panopticon-fork/connector/releases/download';

foreach (['a tag per version' => "$release/v{version}/", 'one tag' => "$release/1.3", 'no trailing slash' => "$release/v{version}"] as $label => $download)
{
	[$result, $dir] = $generate([$beta], BASE, 'release', '', null, $download);
	expect("download base accepted: $label", $result, null);
	$url = str_replace('{version}', '1.3.0-beta.1', rtrim($download, '/')) . '/pkg_panopticon-1.3.0-beta.1.zip';
	expect("download URL written: $label", [str_contains(file_get_contents("$dir/beta.xml"), ">$url<") ? 0 : 1, ''], null);
}

$refused = [
	'empty'            => '',
	'next to the feed' => BASE,
	'HTTP'             => 'http://github.com/o/r/releases/download/v1',
	'another host'     => 'https://github.com.example.org/o/r/releases/download/v1',
	'asset host'       => 'https://objects.githubusercontent.com/o/r/releases/download/v1',
	'user info'        => 'https://github.com@example.org/o/r/releases/download/v1',
	'no tag'           => "$release/",
	'two tags'         => "$release/a/b",
	'dot segment'      => "$release/..",
	'query'            => "$release/v1?x=1",
	'archive'          => 'https://github.com/o/r/archive/refs/tags/v1',
	'other token'      => "$release/{tag}",
];

foreach ($refused as $label => $download)
{
	expect("download base refused by the generator: $label",
		$generate([$beta], BASE, 'release', '', null, $download)[0], 'the download base must be');
	expect("download base refused by the check: $label",
		run('feed-check.php', [$good, BASE, 'release', '', $download, $beta]), 'the download base must be');
}

foreach (['getpanopticon', 'Akeeba'] as $owner)
{
	expect("download base of $owner refused", $generate([$beta], BASE, 'release', '', null,
		"https://github.com/$owner/r/releases/download/v1")[0], 'must not be an upstream address');
}

// A release only takes the approved repository; a test build takes any.
$others = [
	'other owner'        => 'other-owner/connector',
	'other repository'   => 'panopticon-fork/other',
	'longer repository'  => 'panopticon-fork/connector-x',
	'shorter repository' => 'panopticon-fork/connect',
	'other case'         => 'Panopticon-Fork/connector',
];

foreach ($others as $label => $repository)
{
	$download = "https://github.com/$repository/releases/download/v{version}";
	expect("release refused by the generator: $label",
		$generate([$beta], BASE, 'release', '', null, $download)[0], 'only takes the approved download repository');
	expect("release refused by the check: $label",
		run('feed-check.php', [$good, BASE, 'release', '', $download, $beta]), 'only takes the approved download repository');
	expect("test build accepted: $label",
		$generate([package('1.3.0-beta.1', $other, 'test')], $other, 'test', '', null, $download)[0], null);
}

// While no repository is entered, no release feed can be written or passed.
foreach (['the placeholder' => '<owner>/<repository>', 'an empty value' => '', 'an owner only' => 'panopticon-fork',
	'a dot segment' => 'panopticon-fork/..'] as $label => $repository)
{
	$none = scripts(BASE, $repository);
	expect("release generation refused with $label", $generate([$beta], BASE, 'release', '', $none)[0],
		'no release without an approved download repository');
	expect("release check refused with $label", run('feed-check.php', [$good, BASE, 'release', '', DOWNLOAD, $beta], $none),
		'no release without an approved download repository');
	expect("test build possible with $label",
		$generate([package('1.3.0-beta.1', $other, 'test')], $other, 'test', '', $none)[0], null);
}

expect('placeholder feed refused as release', run('feed-check.php', [$good, $placeholder, 'release', '', DOWNLOAD, $beta]), 'only allowed with --test-build');

printf("%d cases, %d unexpected\n", $cases, $failed);
exit($failed ? 1 : 0);
