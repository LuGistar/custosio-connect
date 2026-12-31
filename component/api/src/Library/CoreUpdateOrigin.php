<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Component\Panopticon\Api\Library;

defined('_JEXEC') || die;

use Joomla\Database\ParameterType;

/**
 * Core updates are read from the core update site only. Cached core records of any other update site are discarded
 * before use.
 */
final class CoreUpdateOrigin
{
	/**
	 * Selects the records which do not belong to a core update site.
	 *
	 * @param   object[]  $records      Core update records with `update_id` and `update_site_id`.
	 * @param   array     $coreSiteIds  IDs of the update sites of the core.
	 *
	 * @return  int[]  Their `update_id` values.
	 * @since   1.2.3
	 */
	public static function foreignUpdateIds(array $records, array $coreSiteIds): array
	{
		$coreSiteIds = array_map('intval', $coreSiteIds);
		$foreign     = [];

		foreach ($records as $record)
		{
			if (!in_array((int) $record->update_site_id, $coreSiteIds, true))
			{
				$foreign[] = (int) $record->update_id;
			}
		}

		return $foreign;
	}

	/**
	 * Removes core update records which do not belong to a core update site. Database errors are passed on to the
	 * caller.
	 *
	 * @param   \Joomla\Database\DatabaseInterface  $db  The database driver.
	 *
	 * @return  bool  Has anything been removed?
	 * @since   1.2.3
	 */
	public static function discardForeignUpdates($db): bool
	{
		$query = $db->getQuery(true)
			->select($db->quoteName('extension_id'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('file'))
			->where($db->quoteName('element') . ' = ' . $db->quote('joomla'));
		$eid   = (int) $db->setQuery($query)->loadResult();

		$query       = $db->getQuery(true)
			->select($db->quoteName('update_site_id'))
			->from($db->quoteName('#__update_sites_extensions'))
			->where($db->quoteName('extension_id') . ' = :eid')
			->bind(':eid', $eid, ParameterType::INTEGER);
		$coreSiteIds = array_map('intval', $db->setQuery($query)->loadColumn() ?: []);

		// Match by element and type as well as by ID.
		$query = $db->getQuery(true)
			->select($db->quoteName(['update_id', 'update_site_id']))
			->from($db->quoteName('#__updates'))
			->where(
				'(' . $db->quoteName('extension_id') . ' = :eid OR (' . $db->quoteName('element') . ' = '
				. $db->quote('joomla') . ' AND ' . $db->quoteName('type') . ' = ' . $db->quote('file') . '))'
			)
			->bind(':eid', $eid, ParameterType::INTEGER);
		$ids   = self::foreignUpdateIds($db->setQuery($query)->loadObjectList() ?: [], $coreSiteIds);

		if (empty($ids))
		{
			return false;
		}

		$query = $db->getQuery(true)
			->delete($db->quoteName('#__updates'))
			->whereIn($db->quoteName('update_id'), $ids, ParameterType::INTEGER);
		$db->setQuery($query)->execute();

		if (empty($coreSiteIds))
		{
			return true;
		}

		// Refresh the core update site.
		$query = $db->getQuery(true)
			->update($db->quoteName('#__update_sites'))
			->set($db->quoteName('last_check_timestamp') . ' = 0')
			->whereIn($db->quoteName('update_site_id'), $coreSiteIds, ParameterType::INTEGER);
		$db->setQuery($query)->execute();

		return true;
	}
}
