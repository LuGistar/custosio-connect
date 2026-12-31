<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Plugin\System\Panopticon\Extension;

use Akeeba\Plugin\System\Panopticon\Library\ErrorReport;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Throwable;

defined('_JEXEC') || die;

/**
 * Records PHP Errors of the Joomla! API application which happen while serving a Panopticon request.
 *
 * The caller only learns that an error occurred; it is not necessarily authenticated. The error, the plugins involved
 * and the stack trace go to the site's log for the site administrator, who can forward them to the plugin's developer.
 *
 * @since 1.0.6
 */
class Panopticon extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
	use DatabaseAwareTrait;

	protected $allowLegacyListeners = false;

	public static function getSubscribedEvents(): array
	{
		return [
			'onError' => 'onError',
		];
	}

	/**
	 * Handles the Joomla! API application's error event.
	 *
	 * @param   Event  $e  The error event object.
	 *
	 * @return  void
	 * @since   1.0.6
	 */
	public function onError(Event $e)
	{
		/**
		 * @var  Throwable       $error
		 * @var  CMSApplication  $app
		 */
		[$error, $app] = array_values($e->getArguments());

		// Make sure this is the API application
		if (!$app instanceof CMSApplication || !$app->isClient('api'))
		{
			return;
		}

		// Make sure we have a fatal error
		if (!$error instanceof \Error)
		{
			return;
		}

		// Make sure this is a request coming from Panopticon
		$userAgent = (string) $app->getInput()->server->getString('HTTP_USER_AGENT');

		if (strpos($userAgent, 'panopticon/') !== 0)
		{
			return;
		}

		$reference = bin2hex(random_bytes(6));

		try
		{
			$this->logError($app, $reference, $error);
		}
		catch (Throwable $e)
		{
			@error_log('Custosio Connect: could not log API error ' . $reference);
		}

		// Set up the HTTP headers
		header('Content-Type: text/plain; charset=utf-8');
		header('X-Panopticon-Debug: enabled');
		header('HTTP/1.1 500 Internal Server Error');

		echo <<< TEXT
Your site experienced a PHP error while trying to serve the API application. This usually means that a third party
plugin is incompatible with this version of Joomla! or PHP.

The details are not shown here. A site administrator can find them in the log file plg_system_panopticon.php in the
site's log folder.

Reference: $reference

TEXT;

		$app->close(500);
	}

	/**
	 * Writes the error, without stack trace arguments and credentials, to the site's log.
	 *
	 * @since   1.2.3
	 */
	private function logError(CMSApplication $app, string $reference, Throwable $error): void
	{
		$secrets = [];

		foreach (['password', 'secret', 'smtppass', 'ftp_pass', 'proxy_pass', 'redis_server_auth'] as $key)
		{
			$secrets[] = (string) $app->get($key, '');
		}

		$text = ErrorReport::format($error, JPATH_ROOT, $secrets);

		// Naming the plugins is a convenience; it must not prevent logging.
		try
		{
			$plugins = [];

			for ($temp = $error, $depth = 0; $temp !== null && $depth < ErrorReport::MAX_CHAIN; $temp = $temp->getPrevious(), $depth++)
			{
				$plugins[] = $this->detectPluginsInError($app, $temp);
			}

			$plugins = array_unique(array_filter($plugins));

			if (!empty($plugins))
			{
				$text = "Plugin(s) involved:\n" . implode("\n", $plugins) . "\n" . $text;
			}
		}
		catch (Throwable $e)
		{
			// Ignore.
		}

		Log::addLogger(['text_file' => 'plg_system_panopticon.php'], Log::ALL, ['plg_system_panopticon']);
		Log::add("API error $reference\n$text", Log::ERROR, 'plg_system_panopticon');
	}

	/**
	 * Detects the plugin in which an error occurred.
	 *
	 * @param   Throwable  $e  The throwable object representing the error.
	 *
	 * @return  string|null  Returns a formatted string containing information about the plugin in which the error
	 *                       occurred. Returns `null` if the error does not belong to any plugin.
	 * @since   1.0.6
	 */
	private function detectPluginsInError(CMSApplication $app, Throwable $e): ?string
	{
		$files = [$e->getFile()];

		foreach ($e->getTrace() as $frame)
		{
			$files[] = $frame['file'] ?? '';
		}

		$folder = null;
		$plugin = null;

		$root = str_replace('\\', '/', JPATH_ROOT);

		foreach ($files as $file)
		{
			$file = str_replace([str_replace('/', '\\', $root), '\\'], [$root, '/'], $file);

			if (preg_match('@^' . preg_quote($root, '@') . '/plugins/([a-z_.\-]+)/([^/]+)/@i', $file, $matches) !== 1)
			{
				continue;
			}

			$folder = $matches[1];
			$plugin = $matches[2];

			$db = $this->getDatabase();
			$query = method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
			$query
				->select($db->quoteName('manifest_cache'))
				->where([
					$db->quoteName('type') . ' = ' . $db->quote('plugin'),
					$db->quoteName('element') . ' = :plugin',
					$db->quoteName('folder') . ' = :folder',
				])
				->from($db->quoteName('#__extensions'))
				->bind(':plugin', $plugin)
				->bind(':folder', $folder);

			try
			{
				$manifest = $db->setQuery($query)->loadResult() ?: null;
			}
			catch (\Exception $e)
			{
				$manifest = null;
			}

			if (empty($manifest))
			{
				return null;
			}

			try
			{
				$manifest = json_decode($manifest, true);
			}
			catch (\Exception $e)
			{
				$manifest = null;
			}

			if (empty($manifest))
			{
				return null;
			}

			$lang = $app->getLanguage();
			$lang->load(
				sprintf('plg_%s_%s', $folder, $plugin),
				JPATH_ADMINISTRATOR,
			);

			// name, author, authorEmail, authorUrl, version
			$name        = $lang->_($manifest['name'] ?? sprintf('plg_%s_%s', $folder, $plugin));
			$version     = $manifest['version'] ?? '(no information)';
			$author      = $manifest['author'] ?? '(no information)';
			$authorEmail = $manifest['authorEmail'] ?? '(no information)';
			$authorUrl   = $manifest['authorUrl'] ?? '(no information)';

			return ErrorReport::sanitise(
				"Plugin: $name; version: $version; folder: $folder; element: $plugin; author: $author; "
				. "author email: $authorEmail; author URL: $authorUrl"
			);
		}

		return null;
	}
}