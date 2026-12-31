<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Plugin\System\Panopticon\Library;

defined('_JEXEC') || die;

use Throwable;

/**
 * Turns an error into log text: no stack trace arguments, no credentials, one line per entry.
 *
 * @since   1.2.3
 */
class ErrorReport
{
	public const MAX_CHAIN = 5;

	private const MAX_FRAMES = 40;

	private const MAX_LINE = 1000;

	private const MAX_TEXT = 32768;

	private const PLACEHOLDER = '[redacted]';

	private const PATTERNS = [
		// Cookie headers carry the session; everything up to the end of the line.
		'~\b((?:set-)?cookie)(\s*:\s*)[^\r\n]+~i'                                                               => '$1$2[redacted]',
		// Authentication headers, with or without their scheme.
		'~\b(authorization|x-joomla-token|x-panopticon-token)(["\']?\s*[:=]\s*)(?:(?:bearer|basic)\s+)?[^\s,;"\']+~i' => '$1$2[redacted]',
		'~\b(bearer|basic)\s+[A-Za-z0-9+/=._-]{8,}~i'                                                              => '$1 [redacted]',
		// Joomla API tokens are the base64 form of "sha256:<user>:<hmac>".
		'~c2hhMjU2O[A-Za-z0-9+/=]{8,}~'                                                                            => '[redacted]',
		// User information in URLs.
		'~\b([a-z][a-z0-9+.-]*://)[^/?#\s"\']+@~i'                                                                  => '$1[redacted]@',
		// name=value, name: value and 'name' => value.
		'~\b([a-z0-9_-]*(?:password|passwd|passphrase|pwd|secret|token|api_?key|private[_-]?key|dlid)[a-z0-9_-]*)(["\']?\s*(?:=>|=|:)\s*)(?:"[^"]*"|\'[^\']*\'|[^\s&,;)]+)~i' => '$1$2[redacted]',
		// "pass" only as a whole name or as the last part of one, so that "bypass" or "passed" stay.
		'~(?<![a-z0-9])((?:[a-z0-9]+[_-])*pass)(["\']?\s*(?:=>|=|:)\s*)(?:"[^"]*"|\'[^\']*\'|[^\s&,;)]+)~i' => '$1$2[redacted]',
	];

	/**
	 * @param   string    $siteRoot  Replaced with [SITE_ROOT].
	 * @param   string[]  $secrets   Literal values which must never appear.
	 */
	public static function format(Throwable $error, string $siteRoot, array $secrets = []): string
	{
		$blocks = [];

		for ($e = $error; $e !== null && count($blocks) < self::MAX_CHAIN; $e = $e->getPrevious())
		{
			$lines = [
				get_class($e) . ': ' . self::sanitise($e->getMessage(), $secrets),
				'in ' . $e->getFile() . '(' . $e->getLine() . ')',
			];

			// Built from the frames: the string form of a trace would contain the arguments.
			foreach (array_slice($e->getTrace(), 0, self::MAX_FRAMES) as $number => $frame)
			{
				$lines[] = sprintf(
					'#%d %s(%s): %s%s%s()',
					$number, $frame['file'] ?? '[internal]', $frame['line'] ?? '', $frame['class'] ?? '',
					$frame['type'] ?? '', $frame['function'] ?? ''
				);
			}

			foreach ($lines as $index => $line)
			{
				$lines[$index] = substr(self::singleLine($line), 0, self::MAX_LINE + 2000 * ($index === 0));
			}

			$blocks[] = implode("\n", $lines);
		}

		$text = implode("\nCaused by:\n", $blocks);

		$text = strlen($siteRoot) > 1 ? str_replace($siteRoot, '[SITE_ROOT]', $text) : $text;

		return substr($text, 0, self::MAX_TEXT);
	}

	/**
	 * @param   string[]  $secrets  Literal values which must never appear.
	 */
	public static function sanitise(string $text, array $secrets = []): string
	{
		foreach ($secrets as $secret)
		{
			if (is_string($secret) && strlen($secret) >= 3)
			{
				$text = str_replace($secret, self::PLACEHOLDER, $text);
			}
		}

		$text = (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);

		return self::singleLine(substr($text, 0, 2000));
	}

	/** Control characters would allow a message to forge log lines. */
	private static function singleLine(string $text): string
	{
		return (string) preg_replace('~[\x00-\x1F\x7F]+~', ' ', $text);
	}
}
