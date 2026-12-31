<?php
// Mutates copies of a freshly built package and requires verify-zip.php to reject each one for the right reason.
// Also requires package-zip.php to stop on foreign files in the source and on a wrong update channel.
// Usage: verify-selftest.php <package.zip> <version> <source dir> <source-date-epoch> <feed base> <release|test>

require __DIR__ . '/feed.php';

[, $package, $version, $src, $epoch, $base, $mode] = $argv;

function edit(string $zipBytes, callable $mutate): string
{
	$file = tempnam(sys_get_temp_dir(), 'mut');
	file_put_contents($file, $zipBytes);
	$zip = new ZipArchive();
	$zip->open($file) === true || exit(2);
	$mutate($zip);
	$zip->close() || exit(2);

	return file_get_contents($file);
}

/** Applies a mutation inside a nested ZIP. */
function nested(string $inner, callable $mutate): callable
{
	return fn(ZipArchive $zip) => $zip->addFromString($inner, edit($zip->getFromName($inner), $mutate));
}

function change(string $name, string $search, string $replace): callable
{
	return function (ZipArchive $zip) use ($name, $search, $replace): void {
		$text = $zip->getFromName($name);
		$new  = str_replace($search, $replace, $text);
		$new !== $text || exit(2);
		$zip->addFromString($name, $new);
	};
}

$com   = 'com_panopticon.zip';
$sys   = 'plg_system_panopticon.zip';
$cases = [
	'unchanged copy (control)'   => [fn(ZipArchive $z) => null, null],
	'changed file'               => [change('script.panopticon.php', '<?php', "<?php\n// x"), 'changed: script.panopticon.php'],
	'changed file, nested'       => [nested($com, change('api/src/Dispatcher/Dispatcher.php', 'core.admin', 'core.manage')), "changed: $com!api/src/Dispatcher/Dispatcher.php"],
	'missing file'               => [fn(ZipArchive $z) => $z->deleteName('LICENSE.txt'), 'missing: LICENSE.txt'],
	'missing notice'             => [fn(ZipArchive $z) => $z->deleteName('NOTICE.md'), 'required file missing: NOTICE.md'],
	'missing third party licence' => [nested($com, fn(ZipArchive $z) => $z->deleteName('backend/vendor/composer/LICENSE')), "required file missing: $com!backend/vendor/composer/LICENSE"],
	'missing file, nested'       => [nested($sys, fn(ZipArchive $z) => $z->deleteName('services/provider.php')), "missing: $sys!services/provider.php"],
	'additional file'            => [fn(ZipArchive $z) => $z->addFromString('evil.php', '<?php'), 'additional: evil.php'],
	'additional file, nested'    => [nested($com, fn(ZipArchive $z) => $z->addFromString('api/src/evil.php', '<?php')), "additional: $com!api/src/evil.php"],
	'wrong package version'      => [change('pkg_panopticon.xml', $version, '1.2.2'), 'wrong version: pkg_panopticon.xml'],
	'wrong version.php'          => [nested($com, change('backend/version.php', $version, '1.2.2')), "wrong version: $com!backend/version.php"],
	'wrong plugin version'       => [nested($sys, change('panopticon.xml', $version, '1.2.2')), "wrong version: $sys!panopticon.xml"],
	'changed metadata only'      => [fn(ZipArchive $z) => $z->setMtimeName('LICENSE.txt', 0x60000000), 'bytes differ'],
];

// Update channel: every manipulation must be reported by the check of the update server itself.
$channel = feedChannel($version);

if ($channel === null)
{
	$server = serverLine('https://updates.example/connector/beta.xml');
	$cases += [
		'update server in a test version'     => [change('pkg_panopticon.xml', '</extension>', "$server</extension>"), 'wrong update server: pkg_panopticon.xml'],
		'update server in a nested manifest'  => [nested($sys, change('panopticon.xml', '</extension>', "$server</extension>")), "wrong update server: $sys!panopticon.xml"],
	];
}
else
{
	$url    = "$base/$channel.xml";
	$other  = "$base/" . ($channel === 'beta' ? 'stable' : 'beta') . '.xml';
	$server = serverLine($url);
	$wrong  = 'wrong update server: pkg_panopticon.xml';
	$cases += [
		'feed of the other channel'           => [change('pkg_panopticon.xml', $url, $other), $wrong],
		'HTTP feed'                           => [change('pkg_panopticon.xml', $url, 'http://' . substr($url, 8)), $wrong],
		'foreign feed'                        => [change('pkg_panopticon.xml', $url, 'https://other.example/beta.xml'), $wrong],
		'missing update server'               => [change('pkg_panopticon.xml', $server, ''), $wrong],
		'second update server'                => [change('pkg_panopticon.xml', '</server>', "</server><server>$url</server>"), $wrong],
		'second update server block'          => [change('pkg_panopticon.xml', $server, $server . $server), $wrong],
		'collection update server'            => [change('pkg_panopticon.xml', 'type="extension" priority', 'type="collection" priority'), $wrong],
		'update server in a nested manifest'  => [nested($sys, change('panopticon.xml', '</extension>', "$server</extension>")), "wrong update server: $sys!panopticon.xml"],
	];
}

$original = file_get_contents($package);
$failed   = 0;

foreach ($cases as $label => [$mutate, $reason])
{
	$candidate = tempnam(sys_get_temp_dir(), 'candidate');
	file_put_contents($candidate, $reason === null ? $original : edit($original, $mutate));
	$output = [];
	exec(
		'php ' . escapeshellarg(__DIR__ . '/verify-zip.php') . ' ' . implode(' ', array_map('escapeshellarg', [$candidate, $package, $version, $base])),
		$output, $status
	);
	$ok = $reason === null
		? $status === 0
		: $status === 1 && str_contains(implode("\n", $output), "FAIL $reason");
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'ok   ' : 'BAD  ') . "$label (exit $status)\n";
	$ok || print(implode("\n", $output) . "\n");
}

// Foreign files committed into a packaged directory. The first entry is the unchanged source (control).
$foreign = [
	null,
	'component/.env',
	'component/backend/src/.env',
	'component/backend/src/config.php',
	'component/backend/tmpl/configuration.php',
	'component/backend/src/debug.log',
	'component/api/src/dump.sql',
	'component/api/src/.hidden/a.php',
	'component/backend/language/en-GB/notes.php',
	'component/backend/vendor/composer/auth.json',
	'plugins/system/panopticon/src/Extension/Panopticon.php.bak',
	'plugins/console/panopticon/services/.DS_Store',
];

foreach ($foreign as $path)
{
	$added = $path === null ? null : "$src/$path";

	if ($added !== null)
	{
		is_dir(dirname($added)) || mkdir(dirname($added), 0755, true);
		file_exists($added) && exit(2);
		file_put_contents($added, 'x');
	}

	$out = tempnam(sys_get_temp_dir(), 'out');
	unlink($out);
	mkdir($out);
	$output = [];
	exec(
		'php ' . escapeshellarg(__DIR__ . '/package-zip.php') . ' '
		. implode(' ', array_map('escapeshellarg', [$src, $out, $version, $epoch, $base, $mode])) . ' 2>&1',
		$output, $status
	);
	$ok = $path === null
		? $status === 0
		: $status === 1 && str_contains(implode("\n", $output), 'unexpected file in ');
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'ok   ' : 'BAD  ') . ($path ?? 'unchanged source (control)') . " (exit $status)\n";
	$ok || print(implode("\n", $output) . "\n");
	$added === null || unlink($added);
}

// Build parameters of the update channel: version, feed base, mode, expected message (null: must build).
$placeholder = 'https://UPDATES.EXAMPLE/connector';
$real        = 'https://updates.panopticon-fork.org/connector';

// The release cases run against this export of the build scripts, with the approved base, download repository and the
// details of NOTICE.md set to test values. The shipped values are not relied on: the owner will replace them.
function approve(string $src, string $base, ?string $repository = 'pnptc-owner/pnptc-repo'): void
{
	$file  = "$src/scripts/build/feed.php";
	$count = 0;
	$code  = preg_replace('/^const APPROVED_FEED_BASE = .*$/m', "const APPROVED_FEED_BASE = '$base';", file_get_contents($file), -1, $count);
	$count === 1 || exit(2);
	$repository ??= '<owner>/<repository>';
	$code = preg_replace('/^const APPROVED_DOWNLOAD_REPOSITORY = .*$/m', "const APPROVED_DOWNLOAD_REPOSITORY = '$repository';", $code, -1, $count);
	$count === 1 && file_put_contents($file, $code) || exit(2);

	$notice = "$src/NOTICE.md";
	file_put_contents($notice, str_replace('TODO(release)', 'test value', file_get_contents($notice))) || exit(2);
}

$other      = 'https://updates.other-fork.org/connector';
$parameters  = [
	['1.3.0', $real, 'release', null],
	['1.3.0-rc.1', $real, 'release', null],
	['1.3.0', $placeholder, 'release', 'only allowed with --test-build'],
	['1.3.0-beta.1', $placeholder, 'release', 'only allowed with --test-build'],
	['1.3.0', $placeholder, 'test', null],
	['1.3.0', 'https://sub.example.org/c', 'release', 'only allowed with --test-build'],
	['1.3.0', 'https://10.0.0.1/c', 'release', 'only allowed with --test-build'],
	['1.3.0', '', 'release', 'plain HTTPS directory URL'],
	['1.3.0', 'http://updates.panopticon-fork.org/c', 'test', 'plain HTTPS directory URL'],
	['1.3.0', "$real/", 'release', 'plain HTTPS directory URL'],
	['1.3.0', "$real?a=1", 'release', 'plain HTTPS directory URL'],
	['1.3.0', 'https://user@updates.panopticon-fork.org', 'release', 'plain HTTPS directory URL'],
	['1.3.0', "$real<x", 'release', 'plain HTTPS directory URL'],
	['1.3.0', 'https://cdn.akeeba.com/updates', 'test', 'upstream address'],
	['1.2.3-fork.9', $real, 'release', 'a test version has no update server'],
	['1.3.0-alpha1', $real, 'release', 'unsupported version'],
	['1.3.0-beta1', $real, 'release', 'unsupported version'],
	['1.3.0-rc1', $real, 'release', 'unsupported version'],
	['1.2.3', $real, 'release', null],
	['1.2.3-beta.1', $real, 'release', null],
	['1.2.2', $real, 'release', 'must be greater than 1.2.2'],
	['1.2.2-rc.1', $real, 'release', 'must be greater than 1.2.2'],
	['1.2.0-beta.1', $real, 'test', 'must be greater than 1.2.2'],
	['1.3.0', $other, 'release', 'only takes the approved feed base'],
	['1.3.0', $other, 'test', null],
	['1.3.0', $real, 'test', 'a test build must not use the approved feed base'],
	['1.3.0-beta.1', $real, 'test', 'a test build must not use the approved feed base'],
	['1.3.0', "$real/sub", 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://UPDATES.panopticon-fork.org/connector', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://raw.githubusercontent.com/getpanopticon/x', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://getpanopticon.github.io', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://s3.amazonaws.com/akeeba-cdn/updates', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://updates.lan/c', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://updates.internal/c', 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://updates.panopticon-fork.org:99999/connector', 'release', 'only takes the approved feed base'],
];

// With a placeholder approved, no release can be built at all.
$unapproved = [
	['1.3.0', 'https://updates.invalid/connector', 'release', 'only allowed with --test-build'],
	['1.3.0-beta.1', $real, 'release', 'only takes the approved feed base'],
	['1.3.0', 'https://updates.invalid/connector', 'test', 'a test build must not use the approved feed base'],
	['1.3.0', $real, 'test', null],
];

// Without a download repository no release is built; test builds and test versions are not affected.
$noRepository = [
	['1.3.0', $real, 'release', 'no release without an approved download repository'],
	['1.3.0-beta.1', $real, 'release', 'no release without an approved download repository'],
	['1.3.0', $other, 'test', null],
	['1.2.3-fork.9', '', 'release', null],
];

function build(string $v, string $b, string $m, ?string $message): void
{
	global $src, $epoch, $failed;

	$out = tempnam(sys_get_temp_dir(), 'out');
	unlink($out);
	mkdir($out);
	$output = [];
	exec(
		'php ' . escapeshellarg(__DIR__ . '/package-zip.php') . ' '
		. implode(' ', array_map('escapeshellarg', [$src, $out, $v, $epoch, $b, $m])) . ' 2>&1',
		$output, $status
	);
	$ok = $message === null ? $status === 0 : $status === 1 && str_contains(implode("\n", $output), $message);
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'ok   ' : 'BAD  ') . "build $v $m '$b' (exit $status)\n";
	$ok || print(implode("\n", $output) . "\n");
}

foreach ([[$real, $parameters], ['https://updates.invalid/connector', $unapproved], [$real, $noRepository, null]] as $set)
{
	[$approved, $list] = $set;
	approve($src, $approved, ...array_slice($set, 2));

	foreach ($list as $case)
	{
		build(...$case);
	}
}

// A packaged text file which still has a TODO(release) keeps releases from being built, in a nested ZIP too.
approve($src, $real);
$ini    = glob("$src/plugins/system/panopticon/language/en-GB/*.sys.ini")[0] ?? exit(2);
$marked = 0;

foreach (["$src/NOTICE.md" => 'NOTICE.md', $ini => 'language/en-GB/' . basename($ini)] as $file => $entry)
{
	$text = file_get_contents($file);
	file_put_contents($file, "$text\n; TODO(release): test\n") || exit(2);

	foreach ([
		['1.3.0', $real, 'release', "TODO(release) left in $entry"],
		['1.3.0-beta.1', $real, 'release', "TODO(release) left in $entry"],
		['1.3.0', $other, 'test', null],
		['1.2.3-fork.9', '', 'release', null],
	] as $case)
	{
		build(...$case);
		$marked++;
	}

	file_put_contents($file, $text) || exit(2);
}

printf("%d cases, %d unexpected\n", count($cases) + count($foreign) + count($parameters) + count($unapproved) + count($noRepository) + $marked, $failed);
exit($failed ? 1 : 0);
