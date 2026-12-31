<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Tests\Unit\Library;

use Akeeba\Component\Panopticon\Api\Library\ChecksumSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ChecksumSourceTest extends TestCase
{
	private const HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	public function testAcceptsHttpsBaseUrls(): void
	{
		$this->assertSame('https://example.org/sums', ChecksumSource::baseUrl(' https://example.org/sums// '));
		$this->assertSame('HTTPS://example.org:8443', ChecksumSource::baseUrl('HTTPS://example.org:8443'));
	}

	public static function refusedUrls(): array
	{
		return [
			[''], [null], [['https://example.org']], ['http://example.org'], ['ftp://example.org'], ['example.org'],
			['https://'], ['https://user@example.org'], ['https://u:p@example.org'], ['https://example.org/?a=1'],
			['https://example.org/#a'], ["https://exa mple.org"], ['https://example.org\\@other.example'],
		];
	}

	#[DataProvider('refusedUrls')]
	public function testRefusesOtherUrls($value): void
	{
		$this->assertNull(ChecksumSource::baseUrl($value));
	}

	public function testDecodesAValidList(): void
	{
		$this->assertSame(
			['a/b.php' => self::HASH, '0' => self::HASH],
			ChecksumSource::decode(gzencode(json_encode((object) ['a/b.php' => strtoupper(self::HASH), '0' => self::HASH])))
		);
	}

	public static function refusedBodies(): array
	{
		$list = static fn(array $data) => gzencode(json_encode((object) $data));

		return [
			'not gzip'       => ['{"a":"b"}'],
			'not json'       => [gzencode('nope')],
			'empty object'   => [gzencode('{}')],
			'list'           => [gzencode('["' . self::HASH . '"]')],
			'nested'         => [gzencode('{"a":{"b":"c"}}')],
			'short hash'     => [$list(['a.php' => 'abc'])],
			'number'         => [$list(['a.php' => 5])],
			'parent'         => [$list(['../a.php' => self::HASH])],
			'inner parent'   => [$list(['a/../../b' => self::HASH])],
			'absolute'       => [$list(['/etc/passwd' => self::HASH])],
			'drive'          => [$list(['C:/x' => self::HASH])],
			'backslash'      => [$list(['a\\b' => self::HASH])],
			'nul'            => [$list(["a\0b" => self::HASH])],
			'long path'      => [$list([str_repeat('a', 1025) => self::HASH])],
			'one bad of two' => [$list(['a.php' => self::HASH, '../b' => self::HASH])],
			'text after hash'    => [$list(['a.php' => self::HASH . 'x'])],
			'newline after hash' => [$list(['a.php' => self::HASH . "\n"])],
			'text before hash'   => [$list(['a.php' => 'x' . self::HASH])],
		];
	}

	#[DataProvider('refusedBodies')]
	public function testRefusesOtherBodies(string $body): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(424);

		ChecksumSource::decode($body);
	}

	/** A list which is valid in every respect except its size. */
	public function testRefusesAValidListWhichIsTooLargeAsDownloaded(): void
	{
		$entries = [];

		for ($i = 0; $i < 60000; $i++)
		{
			$entries["file$i.php"] = self::HASH;
		}

		// Stored without compression, so the download is larger than allowed while the content is far below its limit.
		$body = gzencode(json_encode($entries), 0);

		$this->assertGreaterThan(ChecksumSource::MAX_COMPRESSED, strlen($body));
		$this->assertLessThan(ChecksumSource::MAX_UNPACKED, strlen(json_encode($entries)));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(424);

		ChecksumSource::decode($body);
	}

	public function testRefusesAValidListWhichIsTooLargeUnpacked(): void
	{
		$body = gzencode('{"a.php":"' . self::HASH . '"' . str_repeat(' ', ChecksumSource::MAX_UNPACKED) . '}');

		$this->assertLessThan(ChecksumSource::MAX_COMPRESSED, strlen($body));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(424);

		ChecksumSource::decode($body);
	}

	public function testHashesRegularFilesOfTheSiteIncludingLinkedOnes(): void
	{
		$base = sys_get_temp_dir() . '/pnptc-' . bin2hex(random_bytes(6));
		mkdir("$base/root", 0700, true);
		mkdir("$base/shared", 0700);
		file_put_contents("$base/shared/file", 'x');
		file_put_contents("$base/root/inside", "a \n\t b");

		$this->assertSame(hash('sha256', 'a b'), ChecksumSource::fileHash("$base/root", 'inside'));
		$this->assertSame('', ChecksumSource::fileHash("$base/root", '../shared/file'));
		$this->assertSame('', ChecksumSource::fileHash("$base/root", "$base/shared/file"));
		$this->assertSame('', ChecksumSource::fileHash("$base/root", 'missing'));

		// Sites may keep directories such as "media" elsewhere and link to them.
		if (@symlink("$base/shared", "$base/root/linked"))
		{
			$this->assertSame(hash('sha256', 'x'), ChecksumSource::fileHash("$base/root", 'linked/file'));
			unlink("$base/root/linked");
		}

		// Only regular files are read; reading a pipe would never return.
		if (function_exists('posix_mkfifo') && posix_mkfifo("$base/shared/pipe", 0600))
		{
			$this->assertSame('', ChecksumSource::fileHash("$base/shared", 'pipe'));
			unlink("$base/shared/pipe");
		}

		unlink("$base/root/inside");
		unlink("$base/shared/file");
		rmdir("$base/shared");
		rmdir("$base/root");
		rmdir($base);
	}
}
