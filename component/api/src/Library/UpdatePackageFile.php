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
 * Names, paths and extraction settings of the core update package in Joomla's temporary directory.
 *
 * Every method which rejects a value throws a RuntimeException with code 400.
 *
 * @since   1.2.3
 */
class UpdatePackageFile
{
	/** A plain ZIP file name: no directories, no leading dot, no control characters, no quotes. */
	private const NAME_PATTERN = '/\A[A-Za-z0-9_][A-Za-z0-9._+~%()-]{0,250}\.zip\z/i';

	/**
	 * The file name of a download URL, without query string and fragment, as Joomla's updater names the file.
	 */
	public static function nameFromUrl(string $url): string
	{
		return basename((string) preg_replace('/[?#].*\z/s', '', $url));
	}

	/**
	 * @param   mixed  $name  The candidate file name.
	 *
	 * @return  string  The unchanged name.
	 */
	public static function assertName($name): string
	{
		if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1)
		{
			throw new RuntimeException('Invalid update package file name.', 400);
		}

		return $name;
	}

	/**
	 * The full path of a package file. An existing entry must be a regular file which resolves to exactly that name
	 * inside the temporary directory. A file which does not exist yet is allowed.
	 *
	 * @param   mixed   $name     The candidate file name.
	 * @param   string  $tmpPath  Joomla's temporary directory.
	 */
	public static function assertPath($name, string $tmpPath): string
	{
		$name = self::assertName($name);
		$path = $tmpPath . '/' . $name;
		$base = realpath($tmpPath);

		if ($base === false)
		{
			throw new RuntimeException('The temporary directory does not exist.', 400);
		}

		clearstatcache(true, $path);

		if (
			(is_link($path) || file_exists($path))
			&& (is_link($path) || !is_file($path) || realpath($path) !== rtrim($base, '/\\') . DIRECTORY_SEPARATOR . $name)
		)
		{
			throw new RuntimeException('The update package file is not a regular file in the temporary directory.', 400);
		}

		return $path;
	}

	/**
	 * The contents of the configuration file read by Joomla's extract.php, or restore.php on Joomla 4.0.0 to 4.0.3.
	 */
	public static function extractionConfig(string $password, string $file, string $siteRoot, bool $legacy): string
	{
		if (!$legacy)
		{
			return "<?php\ndefined('_JOOMLA_UPDATE') or die('Restricted access');\n"
				. '$extractionSetup = ' . var_export([
					'security.password' => $password,
					'setup.sourcefile'  => $file,
					'setup.destdir'     => $siteRoot,
				], true) . ";\n";
		}

		return "<?php\ndefined('_AKEEBA_RESTORATION') or die('Restricted access');\n"
			. '$restoration_setup = ' . var_export([
				'kickstart.security.password'     => $password,
				'kickstart.tuning.max_exec_time'  => '5',
				'kickstart.tuning.run_time_bias'  => '75',
				'kickstart.tuning.min_exec_time'  => '0',
				'kickstart.procengine'            => 'direct',
				'kickstart.setup.sourcefile'      => $file,
				'kickstart.setup.destdir'         => $siteRoot,
				'kickstart.setup.restoreperms'    => '0',
				'kickstart.setup.filetype'        => 'zip',
				'kickstart.setup.dryrun'          => '0',
				'kickstart.setup.renamefiles'     => [],
				'kickstart.setup.postrenamefiles' => false,
			], true) . ";\n";
	}
}
