<?php
// Checks beta.xml and stable.xml against the packages they offer. Independent of the generator.
// Usage: feed-check.php <feed dir> <feed base> <release|test> <php minimum|""> <download base> <package.zip>...

require __DIR__ . '/feed.php';

$argv = array_slice($argv, 1);

if (count($argv) < 6)
{
	fwrite(STDERR, "feed-check: no package given\n");
	exit(2);
}

[$dir, $base, $mode, $phpMinimum, $download] = array_splice($argv, 0, 5);
$problems = [];
$packages = [];

try
{
	feedBase($base, $mode !== 'release');
}
catch (InvalidArgumentException $e)
{
	$problems[] = $e->getMessage();
}

try
{
	$download = downloadBase($download, $mode !== 'release');
}
catch (InvalidArgumentException $e)
{
	$problems[] = $e->getMessage();
}

foreach ($argv as $package)
{
	if (preg_match('/^pkg_panopticon-(.+)\.zip$/D', basename($package), $parts) !== 1 || !is_file($package))
	{
		$problems[] = "not a package: $package";

		continue;
	}

	$packages[$parts[1]] = $package;

	// The package itself: its version must be a release and it must follow the feed of its channel, and only that.
	try
	{
		$channel = feedChannel($parts[1]) ?? throw new InvalidArgumentException("a test version must not be offered: $parts[1]");
		$found   = [];
		$entries = packageEntries(file_get_contents($package), '', $found);

		foreach ([...$found, ...updateServerProblems($entries, "$base/$channel.xml")] as $problem)
		{
			$problems[] = basename($package) . ": $problem";
		}
	}
	catch (InvalidArgumentException $e)
	{
		$problems[] = $e->getMessage();
	}
}

$stable  = fn(string $version): bool => preg_match(STABLE_VERSION, $version) === 1;
$offered = [];

foreach (['beta.xml', 'stable.xml'] as $file)
{
	if (!is_file("$dir/$file"))
	{
		$needed = $file === 'beta.xml' || array_filter([...array_keys($packages), ...$offered['beta.xml'] ?? []], $stable);
		$needed && $problems[] = "missing feed: $file";

		continue;
	}

	$text = file_get_contents("$dir/$file");
	$xml  = new DOMDocument();

	if (str_contains($text, '<!DOCTYPE') || !@$xml->loadXML($text) || $xml->documentElement->nodeName !== 'updates')
	{
		$problems[] = "$file: not an update list";

		continue;
	}

	preg_match('/##[A-Z0-9_]+##/', $text, $token) && $problems[] = "$file: unresolved token $token[0]";
	stripos($text, 'http:') !== false && $problems[] = "$file: not HTTPS";
	$offered[$file] = [];

	foreach ($xml->documentElement->childNodes as $update)
	{
		if (!$update instanceof DOMElement)
		{
			continue;
		}

		if ($update->nodeName !== 'update')
		{
			$problems[] = "$file: unexpected element $update->nodeName";

			continue;
		}

		$fields = [];

		foreach ($update->childNodes as $child)
		{
			$child instanceof DOMElement && $fields[$child->nodeName][] = $child;
		}

		$version = trim(($fields['version'][0] ?? null)?->textContent ?? '');
		$where   = "$file $version";
		isset($offered[$file]) && in_array($version, $offered[$file], true) && $problems[] = "$where: offered twice";
		$offered[$file][] = $version;

		if (!$stable($version) && !preg_match(PRERELEASE_VERSION, $version))
		{
			$problems[] = "$where: not a release version";
		}
		elseif ($file === 'stable.xml' && !$stable($version))
		{
			$problems[] = "$where: prerelease in stable.xml";
		}

		$once = ['name', 'description', 'element', 'type', 'client', 'version', 'downloads', 'sha256', 'sha384', 'sha512', 'targetplatform'];
		$file === 'stable.xml' && $once[] = 'tags';
		$phpMinimum !== '' && $once[] = 'php_minimum';

		foreach ($once as $name)
		{
			count($fields[$name] ?? []) === 1 || $problems[] = "$where: needs exactly one $name";
		}

		foreach (array_diff(array_keys($fields), $once) as $name)
		{
			$problems[] = "$where: unexpected element $name";
		}

		$value = fn(string $name): string => trim(($fields[$name][0] ?? null)?->textContent ?? '');

		$value('element') === 'pkg_panopticon' || $problems[] = "$where: wrong element";
		$value('type') === 'package' || $problems[] = "$where: wrong type";
		$value('client') === 'site' || $problems[] = "$where: wrong client";
		$phpMinimum === '' || $value('php_minimum') === $phpMinimum || $problems[] = "$where: wrong php_minimum";

		if ($file === 'stable.xml' && isset($fields['tags']))
		{
			$tags = $fields['tags'][0]->getElementsByTagName('*');
			$tags->length === 1 && $tags[0]->nodeName === 'tag' && $tags[0]->textContent === 'stable'
			|| $problems[] = "$where: the only tag must be stable";
		}

		$platform = $fields['targetplatform'][0] ?? null;
		$platform?->getAttribute('name') === 'joomla' && $platform->getAttribute('version') === '(5\.4|6\.2)'
		|| $problems[] = "$where: wrong targetplatform";

		$urls = $update->getElementsByTagName('downloadurl');
		$urls->length === 1 && trim($urls[0]->textContent) === downloadUrl($download, $version)
		|| $problems[] = "$where: wrong download URL";

		if (!isset($packages[$version]))
		{
			$problems[] = "$where: no package for this version";

			continue;
		}

		foreach (['sha256', 'sha384', 'sha512'] as $algorithm)
		{
			// Untrimmed: Joomla compares the checksum, so it must be written without any whitespace.
			($fields[$algorithm][0] ?? null)?->textContent === hash_file($algorithm, $packages[$version])
			|| $problems[] = "$where: wrong $algorithm";
		}
	}
}

foreach (array_keys($packages) as $version)
{
	foreach ($stable($version) ? ['beta.xml', 'stable.xml'] : ['beta.xml'] as $file)
	{
		in_array($version, $offered[$file] ?? [], true) || $problems[] = "$file: $version is not offered";
	}
}

if (array_filter($offered['beta.xml'] ?? [], $stable) !== [] || isset($offered['stable.xml']))
{
	$inBeta = array_values(array_filter($offered['beta.xml'] ?? [], $stable));
	$inBeta === ($offered['stable.xml'] ?? []) || $problems[] = 'beta.xml and stable.xml differ in their stable releases';
}

foreach ($problems as $problem)
{
	echo "FAIL $problem\n";
}

echo 'feed-check: ' . count($packages) . ' package(s), ' . count($problems) . " problem(s)\n";
exit($problems ? 1 : 0);
