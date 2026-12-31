<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Tests\Unit\Library;

use Akeeba\Component\Panopticon\Api\Library\UpdatePackageFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class UpdatePackageFileTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/pnptc-' . bin2hex(random_bytes(6));
		mkdir($this->root . '/tmp', 0700, true);
		file_put_contents($this->root . '/outside.zip', 'x');
	}

	protected function tearDown(): void
	{
		foreach (array_merge(glob($this->root . '/tmp/*'), glob($this->root . '/*')) as $path)
		{
			is_dir($path) && !is_link($path) ? @rmdir($path) : @unlink($path);
		}

		@rmdir($this->root . '/tmp');
		@rmdir($this->root);
	}

	public static function acceptedNames(): array
	{
		return [
			['Joomla_5.4.12-Stable-Update_Package.zip'],
			['Joomla_6.0.0-alpha1-Alpha-Update_Package.zip'],
			['Joomla_5.4.13-dev+pr.45000-Development-Update_Package.zip'],
			['Joomla%205.zip'],
			['panopticon-itest-0a1b2c3d.zip'],
		];
	}

	#[DataProvider('acceptedNames')]
	public function testAcceptsPackageNames(string $name): void
	{
		$this->assertSame($this->root . '/tmp/' . $name, UpdatePackageFile::assertPath($name, $this->root . '/tmp'));
	}

	public static function refusedNames(): array
	{
		return [
			[''], ['../x.zip'], ['a/x.zip'], ['a\\x.zip'], ["x.zip\0.php"], ["x.zip\n"], ['.x.zip'], ['x.php'],
			['x.zip.php'], ["x'.zip"], ['x y.zip'], ['/etc/x.zip'], [['x.zip']], [null], [5],
		];
	}

	#[DataProvider('refusedNames')]
	public function testRefusesOtherNames($name): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(400);

		UpdatePackageFile::assertPath($name, $this->root . '/tmp');
	}

	public function testRefusesDirectory(): void
	{
		mkdir($this->root . '/tmp/dir.zip');
		$this->expectExceptionCode(400);

		UpdatePackageFile::assertPath('dir.zip', $this->root . '/tmp');
	}

	public static function linkTargets(): array
	{
		return ['outside' => ['outside.zip'], 'dangling' => ['nowhere.zip']];
	}

	#[DataProvider('linkTargets')]
	public function testRefusesLinks(string $target): void
	{
		if (!@symlink($this->root . '/' . $target, $this->root . '/tmp/link.zip'))
		{
			$this->markTestSkipped('Symbolic links are not available.');
		}

		$this->expectExceptionCode(400);

		UpdatePackageFile::assertPath('link.zip', $this->root . '/tmp');
	}

	public function testAcceptsExistingFileBelowLinkedTmpDirectory(): void
	{
		file_put_contents($this->root . '/tmp/x.zip', 'x');

		if (!@symlink($this->root . '/tmp', $this->root . '/tmplink'))
		{
			$this->markTestSkipped('Symbolic links are not available.');
		}

		$this->assertSame($this->root . '/tmplink/x.zip', UpdatePackageFile::assertPath('x.zip', $this->root . '/tmplink'));
	}

	public function testNameFromUrlDropsQueryAndFragment(): void
	{
		$this->assertSame('a.zip', UpdatePackageFile::nameFromUrl('https://example.org/d/a.zip?token=a/b#c'));
	}

	public function testExtractionConfigKeepsValuesLiteral(): void
	{
		$value = "a'b\\c\$d\"";

		if (!defined('_JOOMLA_UPDATE'))
		{
			define('_JOOMLA_UPDATE', 1);
		}

		if (!defined('_AKEEBA_RESTORATION'))
		{
			define('_AKEEBA_RESTORATION', 1);
		}

		foreach ([false, true] as $legacy)
		{
			$file = $this->root . '/tmp/config.php';
			file_put_contents($file, UpdatePackageFile::extractionConfig($value, "$value.zip", "/srv/$value", $legacy));
			$extractionSetup = $restoration_setup = [];
			include $file;
			$setup  = $legacy ? $restoration_setup : $extractionSetup;
			$prefix = $legacy ? 'kickstart.' : '';

			$this->assertSame($value, $setup[$prefix . 'security.password']);
			$this->assertSame("$value.zip", $setup[$prefix . 'setup.sourcefile']);
			$this->assertSame("/srv/$value", $setup[$prefix . 'setup.destdir']);
			unlink($file);
		}
	}
}
