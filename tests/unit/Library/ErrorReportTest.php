<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Tests\Unit\Library;

use Akeeba\Plugin\System\Panopticon\Library\ErrorReport;
use Error;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ErrorReportTest extends TestCase
{
	public static function credentials(): array
	{
		return [
			['Authorization: Bearer abcDEF123456'],
			['X-Joomla-Token: abcDEF123456'],
			['sent Bearer abcDEF123456 along'],
			['token c2hhMjU2OabcDEF123456'],
			['https://user:abcDEF123456@example.org/x'],
			['password=abcDEF123456'],
			["'db_password' => 'abcDEF123456'"],
			['api_key: abcDEF123456'],
			['dlid=abcDEF123456'],
			['literal abcDEF123456 from the configuration'],
			['pass=abcDEF123456'],
			['db_pass: abcDEF123456'],
			['passphrase=abcDEF123456'],
			["private_key => 'abcDEF123456'"],
			['Cookie: a=1; session=abcDEF123456; b=2'],
			['Set-Cookie: id=abcDEF123456; Path=/'],
			['ftp://user:p@abcDEF123456@example.org/x'],
		];
	}

	#[DataProvider('credentials')]
	public function testRemovesCredentials(string $message): void
	{
		$secrets = str_contains($message, 'literal') ? ['abcDEF123456'] : [];

		$this->assertStringNotContainsString('abcDEF123456', ErrorReport::sanitise($message, $secrets));
	}

	public static function harmless(): array
	{
		return [
			['Foo::bar(): Argument #1 ($password) must be of type string, int given'],
			['bypass: true, passed=3, compass: north'],
			['see https://example.org/?mail=a@example.org'],
			['The cookie jar is empty'],
		];
	}

	#[DataProvider('harmless')]
	public function testKeepsOrdinaryMessages(string $message): void
	{
		$this->assertSame($message, ErrorReport::sanitise($message));
	}

	public function testBoundsFramesChainAndLength(): void
	{
		$recurse = static function (int $depth, $recurse): Error {
			return $depth > 0 ? $recurse($depth - 1, $recurse) : new Error(str_repeat('m', 5000));
		};
		$error = $recurse(200, $recurse);
		$text  = ErrorReport::format($error, '');

		$this->assertStringContainsString('#39 ', $text);
		$this->assertStringNotContainsString('#40 ', $text);

		for ($i = 0; $i < 20; $i++)
		{
			$error = new Error("level$i " . str_repeat('x', 5000), 0, $error);
		}

		$text = ErrorReport::format($error, '');

		$this->assertSame(ErrorReport::MAX_CHAIN - 1, substr_count($text, 'Caused by:'));
	}

	public function testBoundsTheTotalLength(): void
	{
		// Every error of the chain has a full trace and a long first line, so only the total limit can shorten the text.
		$recurse = static function (int $depth, $recurse): Error {
			if ($depth > 0)
			{
				return $recurse($depth - 1, $recurse);
			}

			$error = null;

			for ($i = 0; $i < ErrorReport::MAX_CHAIN; $i++)
			{
				$error = new Error(str_repeat('x', 5000), 0, $error);
			}

			return $error;
		};

		$this->assertSame(32768, strlen(ErrorReport::format($recurse(60, $recurse), '')));
	}

	public function testFormatOmitsArgumentsAndKeepsOneLinePerMessage(): void
	{
		$previous = ini_set('zend.exception_ignore_args', '0');
		$throw    = static function (string $argument): void {
			throw new Error("first\nsecond", 0, new RuntimeException('inner'));
		};

		try
		{
			$throw('argSECRET1');
			$this->fail('Nothing thrown');
		}
		catch (Error $error)
		{
			$this->assertStringContainsString('argSECRET1', $error->getTraceAsString(), 'The test needs arguments in traces');
			$text = ErrorReport::format($error, __DIR__);
		}
		finally
		{
			ini_set('zend.exception_ignore_args', (string) $previous);
		}

		$this->assertStringNotContainsString('argSECRET1', $text);
		$this->assertStringContainsString('Error: first second', $text);
		$this->assertStringContainsString("Caused by:\nRuntimeException: inner", $text);
		$this->assertStringContainsString('[SITE_ROOT]', $text);
		$this->assertStringNotContainsString(__DIR__, $text);
	}
}
