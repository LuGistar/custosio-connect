<?php
/*
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nikolaos Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Tests\Unit\Library;

use Akeeba\Component\Panopticon\Api\Library\CoreUpdateOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CoreUpdateOriginTest extends TestCase
{
	public static function records(): iterable
	{
		// label => [[update_id, update_site_id], ...], core update sites, expected foreign update_id values
		yield 'no records' => [[], [1], []];
		yield 'core site only' => [[[10, 1]], [1], []];
		yield 'other site only' => [[[10, 7]], [1], [10]];
		yield 'both, other first' => [[[10, 7], [11, 1]], [1], [10]];
		yield 'both, core first' => [[[10, 1], [11, 7]], [1], [11]];
		yield 'several core sites' => [[[10, 1], [11, 3], [12, 7]], [1, 3], [12]];
		yield 'IDs as database strings' => [[['10', '1'], ['11', '7']], ['1'], [11]];
		yield 'no core site known' => [[[10, 1], [11, 7]], [], [10, 11]];
		yield 'record without update site' => [[[10, 0]], [1], [10]];
	}

	#[DataProvider('records')]
	public function testForeignUpdateIds(array $rows, array $coreSiteIds, array $expected): void
	{
		$records = array_map(fn(array $row) => (object) ['update_id' => $row[0], 'update_site_id' => $row[1]], $rows);

		self::assertSame($expected, CoreUpdateOrigin::foreignUpdateIds($records, $coreSiteIds));
	}
}
