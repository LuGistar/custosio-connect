<?php
// Assembles pkg_panopticon-<version>.zip deterministically. Allow list; stops on anything unexpected.
// Usage: package-zip.php <source dir> <output dir> <version> <source-date-epoch> [<feed base> <release|test>]

require __DIR__ . '/feed.php';

[, $src, $out, $version, $epoch] = $argv;
$base  = $argv[5] ?? '';
$mode  = $argv[6] ?? 'release';
$epoch = (int) $epoch;
$marked = [];
$date  = gmdate('Y-m-d', $epoch);

function fail(string $message): never
{
	fwrite(STDERR, "package-zip: $message\n");
	exit(1);
}

/** All files below $dir as relative name => contents. */
function files(string $dir): array
{
	$result = [];

	foreach (scandir($dir) ?: fail("cannot read $dir") as $name)
	{
		if ($name === '.' || $name === '..')
		{
			continue;
		}

		$path = "$dir/$name";
		is_link($path) && fail("symbolic link: $path");

		if (!is_dir($path))
		{
			$result[$name] = file_get_contents($path);

			continue;
		}

		foreach (files($path) as $child => $contents)
		{
			$result["$name/$child"] = $contents;
		}
	}

	return $result;
}

/** Replaces exactly one match; anything else means the source changed and this script must be reviewed. */
function replaceOnce(string $pattern, string $replacement, string $subject, string $where): string
{
	preg_match_all($pattern, $subject) === 1 || fail("expected exactly one $pattern in $where");

	return preg_replace($pattern, $replacement, $subject);
}

function stampManifest(string $xml, string $version, string $date, string $where): string
{
	$xml = replaceOnce('#<version>[^<]*</version>#', "<version>$version</version>", $xml, $where);

	return replaceOnce('#<creationDate>[^<]*</creationDate>#', "<creationDate>$date</creationDate>", $xml, $where);
}

function stampTokens(string $text, string $version, string $date, string $where): string
{
	$text = replaceOnce('/##VERSION##/', $version, $text, $where);

	return replaceOnce('/##DATE##/', $date, $text, $where);
}

function select(array $files, string $allow, string $where): array
{
	foreach (array_keys($files) as $name)
	{
		// A local configuration file has a permitted type, so it is refused by name.
		preg_match($allow, $name) && !preg_match('#(^|/)config(uration)?\.php$#i', $name)
		|| fail("unexpected file in $where: $name");
	}

	return $files;
}

function zip(array $entries, int $epoch): string
{
	global $marked;
	ksort($entries, SORT_STRING);
	$target = tempnam(sys_get_temp_dir(), 'zip');
	$zip    = new ZipArchive();
	$zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true || fail('cannot create ZIP');

	foreach ($entries as $name => $contents)
	{
		// Seen here because the nested ZIPs are compressed.
		str_contains($contents, 'TODO(release)') && $marked[] = $name;
		$zip->addFromString($name, $contents)
		&& $zip->setMtimeName($name, $epoch)
		&& $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)
		|| fail("cannot add $name");
	}

	$zip->close() || fail('cannot write ZIP');
	$bytes = file_get_contents($target);
	unlink($target);

	return $bytes;
}

// Relative path without dot files or dot directories. Each directory only takes the file types it ships today.
const PATH = '(?:[\w-][\w.-]*/)*[\w-][\w.-]*';
const PHP  = PATH . '\.php';
const INI  = PATH . '\.ini';

$component = files("$src/component");
unset($component['LICENSE.txt'], $component['script.panopticon.php']);
isset($component['backend/panopticon.xml']) && fail('component/backend/panopticon.xml must not be in the source');
isset($component['backend/version.php']) && fail('component/backend/version.php must not be in the source');
isset($component['panopticon.xml']) || fail('component manifest missing');
isset($component['backend/vendor/autoload.php']) || fail('Composer autoloader missing');

$component['panopticon.xml']         = stampManifest($component['panopticon.xml'], $version, $date, 'component/panopticon.xml');
$component['backend/panopticon.xml'] = $component['panopticon.xml'];
$component['backend/version.php']    = stampTokens(
	file_get_contents("$src/build/templates/version.php"), $version, $date, 'build/templates/version.php'
);

$outer = [
	'com_panopticon.zip' => zip(select(
		$component,
		'#^(panopticon\.xml|api/src/' . PHP . '|backend/(access\.xml|config\.xml|panopticon\.xml|version\.php'
		. '|(services|src|tmpl)/' . PHP . '|language/' . INI . '|sql/' . PATH . '\.sql'
		. '|vendor/(' . PHP . '|composer/installed\.json|composer/LICENSE)))$#D',
		'component'
	), $epoch),
];

foreach (['console', 'system', 'webservices'] as $group)
{
	$plugin = files("$src/plugins/$group/panopticon");
	isset($plugin['panopticon.xml']) || fail("$group plugin manifest missing");
	$plugin['panopticon.xml'] = stampManifest($plugin['panopticon.xml'], $version, $date, "plugin $group");

	$outer["plg_{$group}_panopticon.zip"] = zip(
		select($plugin, '#^(panopticon\.xml|(services|src)/' . PHP . '|language/' . INI . ')$#D', "plugin $group"), $epoch
	);
}

// The update server depends on the version only: a beta or release candidate follows beta.xml, a release stable.xml.
try
{
	$channel = feedChannel($version);

	if ($channel === null)
	{
		$base === '' || throw new InvalidArgumentException('a test version has no update server');
		$servers = '';
	}
	else
	{
		in_array($mode, ['release', 'test'], true) || throw new InvalidArgumentException("unknown build mode: $mode");
		$servers = '    ' . serverLine(feedBase($base, $mode === 'test') . "/$channel.xml") . "\n";
		// A release is only of use when its download place is known.
		$mode === 'test' || downloadRepository();
	}
}
catch (InvalidArgumentException $e)
{
	fail($e->getMessage());
}

$languages = select(files("$src/build/templates/language"), '#^[a-z]{2}-[A-Z]{2}/pkg_panopticon\.sys\.ini$#', 'package languages');

foreach ($languages as $name => $contents)
{
	$outer["language/$name"] = $contents;
}

$outer['pkg_panopticon.xml']    = replaceOnce(
	'/##UPDATESERVERS##\n/', $servers, stampTokens(
		file_get_contents("$src/build/templates/pkg_panopticon.xml"), $version, $date, 'build/templates/pkg_panopticon.xml'
	), 'build/templates/pkg_panopticon.xml'
);
$outer['script.panopticon.php'] = file_get_contents("$src/component/script.panopticon.php");
$outer['LICENSE.txt']           = file_get_contents("$src/component/LICENSE.txt");
$outer['NOTICE.md']             = file_get_contents("$src/NOTICE.md");

$package = zip($outer, $epoch);

// Details the owner still has to fill in must not reach a release.
$channel === null || $mode === 'test' || !$marked || fail('TODO(release) left in ' . implode(', ', $marked));

file_put_contents("$out/pkg_panopticon-$version.zip", $package) || fail('cannot write package');
