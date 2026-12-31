<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Component\Panopticon\Api\Library;

defined('_JEXEC') || die;

use RuntimeException;

/**
 * The list of reference checksums for the core files: where it may come from, what it may contain and how a file of
 * the site is compared with it.
 *
 * @since   1.2.3
 */
class ChecksumSource
{
	/** A list of a complete Joomla! release is about 0.5 MiB compressed and 1.3 MiB unpacked. */
	public const MAX_COMPRESSED = 4194304;

	public const MAX_UNPACKED = 16777216;

	/** The width of the database column. */
	public const MAX_PATH = 1024;

	/**
	 * The normalised base URL, or NULL if the value is not a usable HTTPS base URL.
	 *
	 * @param   mixed  $value  The value received from the caller.
	 */
	public static function baseUrl($value): ?string
	{
		if (!is_string($value))
		{
			return null;
		}

		$value = trim($value);

		if (preg_match('/[\x00-\x20\x7F\\\\]/', $value) || preg_match('#\Ahttps://#i', $value) !== 1)
		{
			return null;
		}

		$parts = parse_url($value);

		if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || strpbrk($value, '?#') !== false)
		{
			return null;
		}

		return rtrim($value, '/');
	}

	/**
	 * Unpacks and validates a downloaded list. Either the whole list is acceptable or none of it.
	 *
	 * @param   string  $body  The gzip compressed JSON object, relative path to SHA-256.
	 *
	 * @return  array  Path to lower case hash.
	 * @throws  RuntimeException
	 */
	public static function decode(string $body): array
	{
		if (strlen($body) > self::MAX_COMPRESSED)
		{
			throw new RuntimeException('The checksum list is too large.', 424);
		}

		$json = @gzdecode($body, self::MAX_UNPACKED + 1);

		if ($json === false || strlen($json) > self::MAX_UNPACKED)
		{
			throw new RuntimeException('The checksum list cannot be unpacked within the size limit.', 424);
		}

		$data = json_decode($json, false, 2);

		if (!is_object($data))
		{
			throw new RuntimeException('The checksum list is not a JSON object.', 424);
		}

		$list = [];

		foreach ((array) $data as $path => $hash)
		{
			$path = (string) $path;

			if (!self::isSafePath($path) || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/i', $hash) !== 1)
			{
				throw new RuntimeException('The checksum list contains an invalid entry.', 424);
			}

			$list[$path] = strtolower($hash);
		}

		if ($list === [])
		{
			throw new RuntimeException('The checksum list is empty.', 424);
		}

		return $list;
	}

	/**
	 * Is this a plain relative path with forward slashes, without "." or ".." segments?
	 */
	public static function isSafePath(string $path): bool
	{
		if ($path === '' || strlen($path) > self::MAX_PATH || preg_match('/[\x00-\x1F\x7F\\\\]|\A[a-z]:/i', $path))
		{
			return false;
		}

		foreach (explode('/', $path) as $segment)
		{
			if ($segment === '' || $segment === '.' || $segment === '..')
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The hash of a file of the site, with runs of white space squashed. An empty string, which matches no listed hash,
	 * if it is missing, unreadable or not a regular file. Symbolic links are followed: keeping directories such as
	 * "media" outside the root and linking to them is a legitimate layout. The hash is only compared, never returned
	 * to the caller.
	 */
	public static function fileHash(string $root, string $path): string
	{
		if (!self::isSafePath($path))
		{
			return '';
		}

		$file = $root . '/' . $path;

		// Devices and pipes must not be read.
		if (!@is_file($file))
		{
			return '';
		}

		$content = @file_get_contents($file);

		if ($content === false)
		{
			return '';
		}

		return hash('sha256', preg_replace('#[\n\r\t\s\v]+#ms', ' ', $content));
	}
}
