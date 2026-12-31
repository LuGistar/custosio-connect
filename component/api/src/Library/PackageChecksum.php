<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Component\Panopticon\Api\Library;

defined('_JEXEC') || die;

/**
 * Verifies a downloaded update package against the size and hashes advertised by the update source.
 *
 * Mirrors Joomla's own UpdateModel::isChecksumValid() (which is private), adding a file size check.
 *
 * @since   1.2.0
 */
class PackageChecksum
{
	/**
	 * Hash algorithms Joomla update sources may advertise, in the order Joomla checks them.
	 *
	 * @since 1.2.0
	 */
	public const ALGORITHMS = ['sha256', 'sha384', 'sha512'];

	/**
	 * Is the file the expected size, and does it match every hash we were given?
	 *
	 * @param   string               $file          The file to check.
	 * @param   int                  $expectedSize  Expected size in bytes; zero or less skips the size check.
	 * @param   array<string,string> $hashes        Algorithm => expected hex digest. Unknown algorithms are ignored.
	 *
	 * @return  bool|null  FALSE when the file is missing or its size or a hash differs; TRUE when at least one hash
	 *                     was compared and all of them match; NULL when the size fits but no hash is known, so the
	 *                     file is not verified.
	 * @since   1.2.0
	 */
	public static function verify(string $file, int $expectedSize, array $hashes): ?bool
	{
		clearstatcache(false, $file);

		if (!is_file($file) || ($expectedSize > 0 && filesize($file) !== $expectedSize))
		{
			return false;
		}

		$verified = null;

		foreach (self::ALGORITHMS as $algorithm)
		{
			$expected = strtolower(trim($hashes[$algorithm] ?? ''));

			if ($expected === '')
			{
				continue;
			}

			if (!hash_equals($expected, (string) hash_file($algorithm, $file)))
			{
				return false;
			}

			$verified = true;
		}

		return $verified;
	}
}
