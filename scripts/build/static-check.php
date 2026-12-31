<?php
// Fails when operative upstream targets (update server, publishing, build files) return.
// Usage: static-check.php (--tree=<dir> | --package=<zip>) --allow=<file> [--feed-url=<url>]
// With --feed-url the package manifest must declare exactly this update server, on its own line; nothing else is
// tolerated.
//        static-check.php --self-test
//
// Allow list, tab separated: path, number of occurrences, trimmed line, reason. Package paths start with "pkg:".
// A line "sha256<TAB>path<TAB>hash<TAB>reason" tolerates one whole unchanged file.

require __DIR__ . '/feed.php';

const PATTERNS = [
	'update-server'  => '#<updateservers|<server\s+type="(extension|collection)"#i',
	'akeeba-feed'    => '#cdn\.akeeba\.com|akeeba\.com/(updates|download)#i',
	'upstream-host'  => '#getpanopticon\.com#i',
	'upstream-repo'  => '#github\.com[/:](getpanopticon|akeeba)/#i',
	'publish-config' => '#release\.method|github\.(organization|repository|token)|bunny|ftpdeploy|sftpdeploy|<scp\b|<ftp\b#i',
	'build-files'    => '#buildfiles#i',
	'feed-url'       => '#<(downloadurl|infourl|detailsurl)\b[^>]*>\s*https?:#i',
	'publish-ci'     => '#gh release (create|upload)|action-gh-release|docker (image )?push\b#i',
];
const FORBIDDEN_PATHS = '#^(\.idea/|\.github/workflows/|build\.xml$|build/build\.properties$)#';
// The scanner and its allow list necessarily name the targets.
const SELF = ['scripts/build/static-check.php', 'scripts/build/static-allow.txt'];

/** @return string[] problems */
function scan(array $files, array $allow, string $prefix, ?string $feedUrl = null): array
{
	$problems = [];
	$lines    = [];
	$hashes   = [];

	foreach ($allow as $row)
	{
		if ($row === '' || $row[0] === '#')
		{
			continue;
		}

		$parts = explode("\t", $row);

		if (count($parts) !== 4)
		{
			$problems[] = "bad allow entry: $row";

			continue;
		}

		[$a, $b, $c] = $parts;

		if ($a === 'sha256')
		{
			str_starts_with($b, 'pkg:') === ($prefix === 'pkg:') && $hashes[$b] = $c;
		}
		elseif (str_starts_with($a, 'pkg:') === ($prefix === 'pkg:'))
		{
			$lines[$a][$c] = (int) $b;
		}
	}

	if ($feedUrl !== null)
	{
		$manifest = $files['pkg_panopticon.xml'] ?? '';
		$pattern  = '#^[ \t]*' . preg_quote(serverLine($feedUrl), '#') . '$#m';

		if (!str_starts_with($feedUrl, 'https://') || preg_match_all($pattern, $manifest) !== 1)
		{
			$problems[] = "update server missing: pkg_panopticon.xml does not declare exactly $feedUrl";
		}
		else
		{
			$files['pkg_panopticon.xml'] = preg_replace($pattern, '', $manifest);
		}
	}

	$found = [];

	foreach ($files as $path => $contents)
	{
		$path = $prefix . $path;

		if (in_array($path, SELF, true))
		{
			continue;
		}

		if (preg_match(FORBIDDEN_PATHS, $path))
		{
			$problems[] = "forbidden path: $path";
		}

		if (isset($hashes[$path]))
		{
			hash('sha256', $contents) === $hashes[$path] || $problems[] = "allowed file changed: $path";
			unset($hashes[$path]);

			continue;
		}

		foreach (explode("\n", $contents) as $number => $line)
		{
			foreach (PATTERNS as $id => $pattern)
			{
				if (preg_match($pattern, $line))
				{
					$found[$path][trim($line)][] = "$id at $path:" . ($number + 1);

					break;
				}
			}
		}
	}

	foreach ($found as $path => $byLine)
	{
		foreach ($byLine as $line => $hits)
		{
			$allowed = $lines[$path][$line] ?? 0;
			count($hits) === $allowed
				|| $problems[] = "$hits[0]: " . count($hits) . " occurrence(s), $allowed allowed: $line";
		}
	}

	foreach ($lines as $path => $byLine)
	{
		foreach (array_keys($byLine) as $line)
		{
			isset($found[$path][$line]) || $problems[] = "stale allow entry: $path: $line";
		}
	}

	foreach (array_keys($hashes) as $path)
	{
		$problems[] = "stale allow entry: $path";
	}

	return $problems;
}

function treeFiles(string $dir): array
{
	$result = [];
	$items  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($items as $item)
	{
		$result[substr($item->getPathname(), strlen($dir) + 1)] = file_get_contents($item->getPathname());
	}

	ksort($result);

	return $result;
}

function zipFiles(string $file, string $prefix = ''): array
{
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::RDONLY) === true || exit(2);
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

		$temp = tempnam(sys_get_temp_dir(), 'scan');
		file_put_contents($temp, $contents);
		$result += zipFiles($temp, "$name!");
	}

	return $result;
}

function selfTest(): int
{
	$samples = [
		'update-server'  => '<server type="extension" priority="1">https://example.org/x.xml</server>',
		'akeeba-feed'    => 'https://cdn.akeeba.com/updates/pkg_panopticon.xml',
		'upstream-host'  => '$base = "https://getpanopticon.com/checksums";',
		'upstream-repo'  => 'https://github.com/getpanopticon/panopticon-connector/releases',
		'publish-config' => 'release.method=github',
		'build-files'    => '<import file="../buildfiles/phing/common.xml"/>',
		'feed-url'       => '<downloadurl type="full">https://example.org/a.zip</downloadurl>',
		'publish-ci'     => 'run: gh release create v1',
	];
	$cases = [];

	foreach ($samples as $id => $sample)
	{
		$cases["detects $id"] = [['a.txt' => $sample], [], "$id at a.txt:1"];
	}

	$line  = $samples['upstream-host'];
	$allow = ["a.php\t1\t$line\treason"];
	$cases += [
		'allowed line passes'      => [['a.php' => "\t$line\n"], $allow, null],
		'second occurrence fails'  => [['a.php' => "$line\n$line\n"], $allow, '2 occurrence(s), 1 allowed'],
		'other file fails'         => [['a.php' => $line, 'b.php' => $line], $allow, 'at b.php:1'],
		'stale entry fails'        => [['a.php' => 'clean'], $allow, 'stale allow entry'],
		'forbidden path fails'     => [['.idea/deployment.xml' => ''], [], 'forbidden path'],
		'changed allowed file'     => [['f.xml' => $line], ["sha256\tf.xml\t" . hash('sha256', 'old') . "\treason"], 'allowed file changed'],
		'clean tree passes'        => [['a.php' => 'https://www.akeeba.com'], [], null],
	];

	$url    = 'https://updates.example/connector/beta.xml';
	$server = '    ' . serverLine($url) . "\n";
	$cases += [
		'expected feed passes'        => [['pkg_panopticon.xml' => $server], [], null, $url],
		'other feed fails'            => [['pkg_panopticon.xml' => str_replace('beta', 'stable', $server)], [], 'update server missing', $url],
		'no feed fails'               => [['pkg_panopticon.xml' => ''], [], 'update server missing', $url],
		'http feed fails'             => [['pkg_panopticon.xml' => serverLine('http://a.org/b.xml')], [], 'update server missing', 'http://a.org/b.xml'],
		'second server fails'         => [['pkg_panopticon.xml' => $server . $samples['update-server']], [], 'update-server at pkg_panopticon.xml', $url],
		'server elsewhere fails'      => [['pkg_panopticon.xml' => $server, 'b.xml' => $server], [], 'update-server at b.xml', $url],
		'feed without option fails'   => [['pkg_panopticon.xml' => $server], [], 'update-server at pkg_panopticon.xml'],
	];

	$failed = 0;

	foreach ($cases as $label => $case)
	{
		[$files, $allowRows, $expected] = $case;
		$problems = scan($files, $allowRows, '', $case[3] ?? null);
		$ok       = $expected === null ? !$problems : str_contains(implode("\n", $problems), $expected);
		$failed   += $ok ? 0 : 1;
		echo ($ok ? 'ok   ' : 'BAD  ') . "$label\n";
	}

	printf("%d cases, %d unexpected\n", count($cases), $failed);

	return $failed ? 1 : 0;
}

$options = getopt('', ['tree:', 'package:', 'allow:', 'feed-url:', 'self-test']);

if (isset($options['self-test']))
{
	exit(selfTest());
}

$package  = $options['package'] ?? null;
$files    = $package ? zipFiles($package) : treeFiles(rtrim($options['tree'], '/'));
$problems = scan(
	$files, file($options['allow'], FILE_IGNORE_NEW_LINES), $package ? 'pkg:' : '', $options['feed-url'] ?? null
);

foreach ($problems as $problem)
{
	echo "FAIL $problem\n";
}

echo 'static-check ' . ($package ? 'package' : 'tree') . ': ' . count($files) . ' files, ' . count($problems) . " problem(s)\n";
exit($problems ? 1 : 0);
