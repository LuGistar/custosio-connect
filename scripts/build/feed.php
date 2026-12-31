<?php
// Rules of the update channel shared by the package build, the static check and the feed generator.

const PRERELEASE_VERSION = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)-(beta|rc)\.[1-9]\d*$/D';
const STABLE_VERSION     = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/D';
const TEST_VERSION       = '/^1\.2\.3-fork\.[1-9]\d*$/D';

// The only feed base a release build accepts. Installed sites keep asking this address: changing it needs a release.
const APPROVED_FEED_BASE = 'https://updates.luluksa.de/panopticon/v1/connector';

// The one GitHub repository, "<owner>/<repository>", release packages are downloaded from. A release build only takes
// this repository, with exactly this spelling; without a valid name no release can be built.
const APPROVED_DOWNLOAD_REPOSITORY = 'LuGistar/custosio-connect';

// Releases must be newer than the upstream release they replace, or installed sites are not offered them.
const RELEASE_FLOOR = '1.2.2';

/** 'beta' or 'stable'; null for a test version, which gets no update server. */
function feedChannel(string $version): ?string
{
	if (preg_match(TEST_VERSION, $version))
	{
		return null;
	}

	$prerelease = preg_match(PRERELEASE_VERSION, $version);

	if (!$prerelease && !preg_match(STABLE_VERSION, $version))
	{
		throw new InvalidArgumentException("unsupported version: $version");
	}

	if (!version_compare($version, RELEASE_FLOOR, '>'))
	{
		throw new InvalidArgumentException('a release version must be greater than ' . RELEASE_FLOOR . ": $version");
	}

	return $prerelease ? 'beta' : 'stable';
}

/**
 * Validates the directory URL of the feeds. A release build only takes the approved one, and no placeholder or
 * reserved host even if that is what is approved. A test build takes any other one, so that a test package never
 * looks like a release.
 */
function feedBase(string $base, bool $testBuild): string
{
	$label = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?';

	if (!preg_match("#^https://($label(?:\.$label)+)(?::[1-9]\d{0,4})?((?:/[A-Za-z0-9._~-]+)*)$#D", $base, $match))
	{
		throw new InvalidArgumentException('the feed base must be a plain HTTPS directory URL without trailing slash');
	}

	$host = strtolower($match[1]);

	if (preg_match('#/\.\.?(/|$)#', $match[2]))
	{
		throw new InvalidArgumentException('the feed base must not contain dot segments');
	}

	if (preg_match('#(^|\.)(akeeba\.com|getpanopticon\.com|akeeba-cdn\.s3\.amazonaws\.com)$#D', $host)
		|| ($host === 'github.com' && preg_match('#^/(getpanopticon|akeeba)(/|$)#i', $match[2])))
	{
		throw new InvalidArgumentException('the feed base must not be an upstream address');
	}

	if (!$testBuild && preg_match('#(\.(example|test|invalid|localhost|local)|(^|\.)example\.(com|net|org)|\.\d+)$#D', $host))
	{
		throw new InvalidArgumentException("placeholder or reserved host $host is only allowed with --test-build");
	}

	if (!$testBuild && $base !== APPROVED_FEED_BASE)
	{
		throw new InvalidArgumentException(
			'a release build only takes the approved feed base, APPROVED_FEED_BASE in scripts/build/feed.php'
		);
	}

	if ($testBuild && $base === APPROVED_FEED_BASE)
	{
		throw new InvalidArgumentException('a test build must not use the approved feed base');
	}

	return $base;
}

/**
 * The approved repository of release packages. Fails while none is entered.
 */
function downloadRepository(): string
{
	if (!preg_match('#^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?/(?!\.\.?$)[A-Za-z0-9._-]+$#D', APPROVED_DOWNLOAD_REPOSITORY))
	{
		throw new InvalidArgumentException(
			'no release without an approved download repository, APPROVED_DOWNLOAD_REPOSITORY in scripts/build/feed.php'
		);
	}

	return APPROVED_DOWNLOAD_REPOSITORY;
}

/**
 * Validates where the feeds tell installed sites to download a package from: the assets of a GitHub release of a
 * repository of the project. The tag may contain {version}, which stands for the version of the package. A release
 * build only takes the approved repository.
 *
 * @return  string  The base without trailing slash.
 */
function downloadBase(string $base, bool $testBuild): string
{
	$pattern = '#^https://github\.com/([A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)/([A-Za-z0-9._-]+)/releases/download/'
		. '((?:[A-Za-z0-9._-]|\{version\})+)/?$#D';

	if (!preg_match($pattern, $base, $match) || in_array($match[2], ['.', '..'], true) || in_array($match[3], ['.', '..'], true))
	{
		throw new InvalidArgumentException(
			'the download base must be https://github.com/<owner>/<repository>/releases/download/<tag>/'
		);
	}

	if (preg_match('#^(getpanopticon|akeeba)$#i', $match[1]))
	{
		throw new InvalidArgumentException('the download base must not be an upstream address');
	}

	if (!$testBuild && "$match[1]/$match[2]" !== downloadRepository())
	{
		throw new InvalidArgumentException('a release build only takes the approved download repository ' . downloadRepository());
	}

	return rtrim($base, '/');
}

/** The address a feed gives for the package of $version. */
function downloadUrl(string $downloadBase, string $version): string
{
	return str_replace('{version}', $version, $downloadBase) . "/pkg_panopticon-$version.zip";
}

/** The only update server declaration a package may contain. */
function serverLine(string $url): string
{
	return '<updateservers><server type="extension" priority="1" name="Custosio Connect">'
		. $url . '</server></updateservers>';
}

/** Flattens a package, including nested ZIPs, to path => contents. */
function packageEntries(string $bytes, string $prefix, array &$problems): array
{
	$file = tempnam(sys_get_temp_dir(), 'zip');
	file_put_contents($file, $bytes);
	$zip = new ZipArchive();

	if ($zip->open($file, ZipArchive::RDONLY) !== true)
	{
		$problems[] = 'unreadable ZIP: ' . ($prefix ?: 'package');

		return [];
	}

	$result = [];

	for ($i = 0; $i < $zip->numFiles; $i++)
	{
		$name     = $prefix . $zip->getNameIndex($i);
		$contents = $zip->getFromIndex($i);

		if (isset($result[$name]) || $contents === false)
		{
			$problems[] = "duplicate or unreadable entry: $name";

			continue;
		}

		$result[$name] = $contents;

		if (str_ends_with($name, '.zip'))
		{
			$result += packageEntries($contents, "$name!", $problems);
		}
	}

	$zip->close();
	unlink($file);

	return $result;
}

/**
 * The package manifest must declare exactly the update server $feed, and no other manifest any. NULL: no server at all.
 *
 * @param   array<string,string>  $entries  As returned by packageEntries().
 *
 * @return  string[]  Problems.
 */
function updateServerProblems(array $entries, ?string $feed): array
{
	$problems = [];

	if ($feed !== null && !str_starts_with($feed, 'https://'))
	{
		$problems[] = "wrong update server: $feed is not an HTTPS URL";
	}

	$feed !== null && !isset($entries['pkg_panopticon.xml']) && $problems[] = 'wrong update server: no package manifest';

	foreach ($entries as $path => $contents)
	{
		if (!str_ends_with(strtolower($path), '.xml'))
		{
			continue;
		}

		$xml = new DOMDocument();

		if (!@$xml->loadXML($contents))
		{
			$problems[] = "unreadable XML: $path";

			continue;
		}

		$servers = [];

		foreach ($xml->getElementsByTagName('server') as $server)
		{
			$servers[] = $server->getAttribute('type') . ' ' . $server->textContent;
		}

		$blocks = $xml->getElementsByTagName('updateservers')->length;
		$wanted = $path === 'pkg_panopticon.xml' && $feed !== null ? ["extension $feed"] : [];

		if ($servers !== $wanted || $blocks !== count($wanted))
		{
			$problems[] = "wrong update server: $path has $blocks block(s) " . json_encode($servers, JSON_UNESCAPED_SLASHES)
				. ', expected ' . json_encode($wanted, JSON_UNESCAPED_SLASHES);
		}
	}

	return $problems;
}
