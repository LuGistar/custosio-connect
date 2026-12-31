<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('_JEXEC') || die;

use Akeeba\Component\Panopticon\Administrator\Model\UpgradeModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Adapter\PackageAdapter;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;

class Pkg_panopticonInstallerScript extends InstallerScript
{
	/**
	 * @var   DatabaseDriver|DatabaseInterface|null
	 * @since 1.0.0
	 */
	protected $dbo;

	protected $minimumPhp = '7.2.5';

	protected $minimumJoomla = '4.0.0';

	/**
	 * The update server addresses which released upstream packages declared (1.0.0 to 1.0.7, and 1.0.8 to 1.2.2).
	 *
	 * @var   string[]
	 * @since 1.2.3
	 */
	private const UPSTREAM_UPDATE_SITES = [
		'https://akeeba-cdn.s3.amazonaws.com/updates/pkg_panopticon.xml',
		'https://cdn.akeeba.com/updates/pkg_panopticon.xml',
	];

	/**
	 * The first PHP version we do NOT support.
	 *
	 * This is deliberately one minor version above the highest version we support, so that we never have to guess how
	 * high the patch level of a version which is not out yet will climb. Rejection is therefore `ge`, not `gt`.
	 *
	 * @var   string
	 * @since 1.2.0
	 */
	protected $maximumPhp = '8.7';

	/**
	 * The first Joomla! version we do NOT support. See the note on $maximumPhp.
	 *
	 * @var   string
	 * @since 1.2.0
	 */
	protected $maximumJoomla = '6.3';

	public function preflight($type, $parent)
	{
		if (!parent::preflight($type, $parent))
		{
			return false;
		}

		if (!$this->checkMaximumVersions())
		{
			return false;
		}

		$this->setDboFromAdapter($parent);

		return true;
	}

	/**
	 * Refuse installation on a PHP or Joomla! version newer than the ones this release was tested against.
	 *
	 * Joomla!'s InstallerScript only enforces the minimum versions. Without this check the package would install on
	 * anything, however new, and fail in ways which look like our bug rather than an unsupported environment.
	 *
	 * @return  bool  True if both versions are within range.
	 * @since   1.2.0
	 */
	private function checkMaximumVersions(): bool
	{
		$app = Factory::getApplication();

		if (!empty($this->maximumPhp) && version_compare(PHP_VERSION, $this->maximumPhp, 'ge'))
		{
			$app->enqueueMessage(
				sprintf(
					'Custosio Connect cannot be installed. It supports PHP versions up to, but not '
					. 'including, PHP %s. This site is running PHP %s.',
					$this->maximumPhp,
					PHP_VERSION
				),
				'error'
			);

			return false;
		}

		if (!empty($this->maximumJoomla) && version_compare(JVERSION, $this->maximumJoomla, 'ge'))
		{
			$app->enqueueMessage(
				sprintf(
					'Custosio Connect cannot be installed. It supports Joomla! versions up to, but not '
					. 'including, Joomla! %s. This site is running Joomla! %s.',
					$this->maximumJoomla,
					JVERSION
				),
				'error'
			);

			return false;
		}

		return true;
	}

	/**
	 * Called after any type of installation / uninstallation action.
	 *
	 * @param   string          $type    Which action is happening (install|uninstall|discover_install|update)
	 * @param   PackageAdapter  $parent  The object responsible for running this script
	 *
	 * @return  bool
	 * @since   1.0.0
	 */
	public function postflight(string $type, PackageAdapter $parent): bool
	{
		$this->setDboFromAdapter($parent);

		// Do not run on uninstall.
		if ($type === 'uninstall')
		{
			return true;
		}

		try
		{
			$this->removeUpstreamUpdateSites();
		}
		catch (Throwable $e)
		{
			Factory::getApplication()->enqueueMessage(
				'The update site of the upstream Akeeba Panopticon Connector package could not be removed. Please '
				. 'remove it manually under System, Update Sites.',
				'warning'
			);
		}

		$model = $this->getUpgradeModel();

		if (empty($model))
		{
			return true;
		}

		return $model->postflight($type, $parent);
	}


	/**
	 * Joomla! keeps the update site of a package which no longer declares one, so an installation upgraded from the
	 * upstream package would still be offered upstream packages.
	 *
	 * Only this package's link to one of the known addresses is removed. The update site record itself stays if another
	 * extension uses it. Records with a known address which no extension is linked to are removed as well. Either all
	 * of this happens or nothing.
	 *
	 * @return  void
	 * @since   1.2.3
	 */
	private function removeUpstreamUpdateSites(): void
	{
		$db = $this->dbo;
		$db->transactionStart();

		try
		{
			$this->unlinkUpstreamUpdateSites($db);
			$this->removeOrphanedUpstreamUpdateSites($db);
			$db->transactionCommit();
		}
		catch (Throwable $e)
		{
			$db->transactionRollback();

			throw $e;
		}
	}

	private function unlinkUpstreamUpdateSites($db): void
	{
		$query = $db->getQuery(true)
			->select($db->quoteName('extension_id'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('package'))
			->where($db->quoteName('element') . ' = ' . $db->quote('pkg_panopticon'));
		$eid   = (int) $db->setQuery($query)->loadResult();

		if ($eid <= 0)
		{
			return;
		}

		$query = $db->getQuery(true)
			->select([$db->quoteName('us.update_site_id'), $db->quoteName('us.location')])
			->from($db->quoteName('#__update_sites', 'us'))
			->join(
				'INNER',
				$db->quoteName('#__update_sites_extensions', 'map'),
				$db->quoteName('map.update_site_id') . ' = ' . $db->quoteName('us.update_site_id')
			)
			->where($db->quoteName('map.extension_id') . ' = ' . $eid);

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $site)
		{
			// Compared here, not in SQL: the database collation may ignore case.
			if (!in_array($site->location, self::UPSTREAM_UPDATE_SITES, true))
			{
				continue;
			}

			$siteId = (int) $site->update_site_id;

			foreach (['#__updates', '#__update_sites_extensions'] as $table)
			{
				$query = $db->getQuery(true)
					->delete($db->quoteName($table))
					->where($db->quoteName('update_site_id') . ' = ' . $siteId)
					->where($db->quoteName('extension_id') . ' = ' . $eid);
				$db->setQuery($query)->execute();
			}

			$query = $db->getQuery(true)
				->select('COUNT(*)')
				->from($db->quoteName('#__update_sites_extensions'))
				->where($db->quoteName('update_site_id') . ' = ' . $siteId);

			if ((int) $db->setQuery($query)->loadResult() === 0)
			{
				$this->deleteUpdateSite($db, $siteId);
			}
		}
	}

	private function removeOrphanedUpstreamUpdateSites($db): void
	{
		$query = $db->getQuery(true)
			->select([$db->quoteName('us.update_site_id'), $db->quoteName('us.location')])
			->from($db->quoteName('#__update_sites', 'us'))
			->join(
				'LEFT',
				$db->quoteName('#__update_sites_extensions', 'map'),
				$db->quoteName('map.update_site_id') . ' = ' . $db->quoteName('us.update_site_id')
			)
			->where($db->quoteName('map.extension_id') . ' IS NULL');

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $site)
		{
			if (in_array($site->location, self::UPSTREAM_UPDATE_SITES, true))
			{
				$this->deleteUpdateSite($db, (int) $site->update_site_id);
			}
		}
	}

	private function deleteUpdateSite($db, int $siteId): void
	{
		foreach (['#__updates', '#__update_sites'] as $table)
		{
			$query = $db->getQuery(true)
				->delete($db->quoteName($table))
				->where($db->quoteName('update_site_id') . ' = ' . $siteId);
			$db->setQuery($query)->execute();
		}
	}

	/**
	 * Set the database object from the installation adapter, if possible
	 *
	 * @param   InstallerAdapter|mixed  $adapter  The installation adapter, hopefully.
	 *
	 * @since   9.3.0
	 * @return  void
	 */
	private function setDboFromAdapter($adapter): void
	{
		$this->dbo = null;

		if (class_exists(InstallerAdapter::class) && ($adapter instanceof InstallerAdapter))
		{
			/**
			 * If this is Joomla 4.2+ the adapter has a protected getDatabase() method which we can access with the
			 * magic property $adapter->db. On Joomla 4.1 and lower this is not available. So, we have to first figure
			 * out if we can actually use the magic property...
			 */

			try
			{
				$refObj = new ReflectionObject($adapter);

				if ($refObj->hasMethod('getDatabase'))
				{
					$this->dbo = $adapter->db;

					return;
				}
			}
			catch (Throwable $e)
			{
				// If something breaks we will fall through
			}
		}

		$this->dbo = Factory::getContainer()->get('DatabaseDriver');
	}

	/**
	 * Get the UpgradeModel of the installed component
	 *
	 * @return  UpgradeModel|null  The upgrade Model. NULL if it cannot be loaded.
	 * @since   1.0.0
	 */
	private function getUpgradeModel(): ?UpgradeModel
	{
		/** @var \Composer\Autoload\ClassLoader $loader */
		$loader = include JPATH_LIBRARIES . '/vendor/autoload.php';
		$loader->setPsr4('Akeeba\\Component\\Panopticon\\Administrator\\', JPATH_ADMINISTRATOR . '/components/com_panopticon/src');

		// Make sure the latest version of the Model file will be loaded, regardless of the OPcache state.
		$filePath = JPATH_ADMINISTRATOR . '/components/com_panopticon/src/Model/UpgradeModel.php';

		clearstatcache();

		if (function_exists('opcache_invalidate'))
		{
			opcache_invalidate($filePath);
		}

		if (!class_exists('\Akeeba\Component\Panopticon\Administrator\Model\UpgradeModel'))
		{
			return null;
		}

		try
		{
			$upgradeModel = new UpgradeModel();
		}
		catch (Throwable $e)
		{
			return null;
		}

		if (method_exists($upgradeModel, 'setDatabase'))
		{
			$upgradeModel->setDatabase($this->dbo ?? Factory::getContainer()->get('DatabaseDriver'));
		}
		elseif (method_exists($upgradeModel, 'setDbo'))
		{
			$upgradeModel->setDbo($this->dbo ?? Factory::getContainer()->get('DatabaseDriver'));
		}

		if (method_exists($upgradeModel, 'init'))
		{
			$upgradeModel->init();
		}

		return $upgradeModel;
	}

}