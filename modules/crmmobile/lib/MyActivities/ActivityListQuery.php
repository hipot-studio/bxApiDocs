<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\MyActivities;

use Bitrix\Crm\ActivityTable;
use Bitrix\Main\DB\SqlHelper;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Text\Emoji;

/**
 * Reads the activities of one responsible user with the permission SQL of their owners.
 */
final class ActivityListQuery
{
	private const ORDER = [
		'DEADLINE' => 'ASC',
		'ID' => 'ASC',
	];

	private const SELECT = [
		'ID',
		'TYPE_ID',
		'PROVIDER_ID',
		'DIRECTION',
		'SUBJECT',
		'PRIORITY',
		'DEADLINE',
		'COMPLETED',
		'OWNER_ID',
		'OWNER_TYPE_ID',
		'ASSOCIATED_ENTITY_ID',
		'RESPONSIBLE_ID',
	];

	/** @var \Closure(array $order, array $filter, array $select, int $offset, int $limit): array */
	private \Closure $reader;
	/**
	 * @var \Closure(int[] $ids): array<int, array{
	 *     DESCRIPTION: string,
	 *     DESCRIPTION_TYPE: int,
	 *     DESCRIPTION_IS_CUT?: bool,
	 * }>
	 */
	private \Closure $descriptionReader;
	/** @var \Closure(int[] $ids): array<int, array> */
	private \Closure $settingsReader;

	public function __construct(
		private readonly int $userId,
		?\Closure $reader = null,
		?\Closure $descriptionReader = null,
		?\Closure $settingsReader = null,
	)
	{
		$this->reader = $reader ?? self::readActivities(...);
		$this->descriptionReader = $descriptionReader ?? self::readDescriptions(...);
		$this->settingsReader = $settingsReader ?? self::readSettings(...);
	}

	public function execute(Preset $preset, string $search, int $offset, int $limit): array
	{
		$rows = ($this->reader)(self::ORDER, $this->buildFilter($preset, $search), self::SELECT, $offset, $limit);

		return $this->addSettings($this->addDescriptions($rows));
	}

	/**
	 * SETTINGS may be large and is needed only by the complete check of some providers:
	 * it is read by id for their rows.
	 */
	private function addSettings(array $rows): array
	{
		$ids = [];
		foreach ($rows as $row)
		{
			if (ActivityCompleteAccess::needsSettings($row))
			{
				$ids[] = (int)$row['ID'];
			}
		}
		if ($ids === [])
		{
			return $rows;
		}

		$settings = ($this->settingsReader)($ids);
		foreach ($rows as $index => $row)
		{
			if (isset($settings[(int)$row['ID']]))
			{
				$rows[$index]['SETTINGS'] = $settings[(int)$row['ID']];
			}
		}

		return $rows;
	}

	/**
	 * The description is long: only its start is read, for the title and the preview of every row.
	 * The rows are already filtered by the permissions, so their descriptions are read by id.
	 */
	private function addDescriptions(array $rows): array
	{
		$ids = array_map(static fn(array $row): int => (int)$row['ID'], $rows);
		if ($ids === [])
		{
			return $rows;
		}

		$descriptions = ($this->descriptionReader)($ids);
		foreach ($rows as $index => $row)
		{
			$description = $descriptions[(int)$row['ID']] ?? null;
			if ($description !== null)
			{
				$rows[$index]['DESCRIPTION'] = $description['DESCRIPTION'];
				$rows[$index]['DESCRIPTION_TYPE'] = $description['DESCRIPTION_TYPE'];
				if (isset($description['DESCRIPTION_IS_CUT']))
				{
					$rows[$index]['DESCRIPTION_IS_CUT'] = $description['DESCRIPTION_IS_CUT'];
				}
			}
		}

		return $rows;
	}

	private function buildFilter(Preset $preset, string $search): array
	{
		$filter = [
			'CHECK_PERMISSIONS' => 'Y',
			'RESPONSIBLE_ID' => $this->userId,
		];

		$completed = match ($preset)
		{
			Preset::MyNotCompleted => 'N',
			Preset::MyCompleted => 'Y',
			Preset::MyAll => null,
		};
		if ($completed !== null)
		{
			$filter['COMPLETED'] = $completed;
		}

		$search = trim($search);
		if ($search !== '')
		{
			// The search index of crm: subject, the start of the description and the titles of the owners
			$filter['SEARCH_CONTENT'] = $search;
		}

		return $filter;
	}

	private static function readActivities(array $order, array $filter, array $select, int $offset, int $limit): array
	{
		$result = \CCrmActivity::GetList(
			$order,
			$filter,
			false,
			false,
			$select,
			['QUERY_OPTIONS' => ['OFFSET' => $offset, 'LIMIT' => $limit]],
		);

		$rows = [];
		while ($row = $result->Fetch())
		{
			$rows[] = $row;
		}

		return $rows;
	}

	private static function readDescriptions(array $ids): array
	{
		$helper = ActivityTable::getEntity()->getConnection()->getSqlHelper();
		$result = ActivityTable::getList([
			'select' => ['ID', 'DESCRIPTION_TYPE', 'DESCRIPTION_START'],
			'filter' => ['@ID' => $ids],
			'runtime' => [
				new ExpressionField(
					'DESCRIPTION_START',
					self::descriptionStartSql($helper),
					['DESCRIPTION_TYPE', 'DESCRIPTION', 'DESCRIPTION'],
				),
			],
		]);

		$descriptions = [];
		while ($row = $result->fetch())
		{
			$type = (int)$row['DESCRIPTION_TYPE'];
			$descriptions[(int)$row['ID']] = self::decodeDescriptionStart((string)$row['DESCRIPTION_START'], $type) + [
				'DESCRIPTION_TYPE' => $type,
			];
		}

		return $descriptions;
	}

	/**
	 * The expression has no fetch modifier of DESCRIPTION, so the emoji of the start are decoded here.
	 * An emoji is stored as a code of 10 characters and decoded into one: whether the start is cut
	 * is known only before decoding, and the rest of a code split by the cut is dropped.
	 *
	 * @internal
	 * @return array{DESCRIPTION: string, DESCRIPTION_IS_CUT: bool}
	 */
	public static function decodeDescriptionStart(string $start, int $type): array
	{
		$isCut = mb_strlen($start) > ActivityTitle::parseLimit($type);
		if ($isCut)
		{
			$start = preg_replace('/(?<!:[0-9a-f]{8}):[0-9a-f]{0,8}$/i', '', $start) ?? $start;
		}

		return [
			'DESCRIPTION' => (string)Emoji::decode($start),
			'DESCRIPTION_IS_CUT' => $isCut,
		];
	}

	/**
	 * The start of the description, a character longer than the parse limit of its type:
	 * the reader sees the text as cut, and ActivityTitle drops a tag left unclosed at its end.
	 * The placeholders are DESCRIPTION_TYPE, DESCRIPTION, DESCRIPTION.
	 *
	 * @internal
	 */
	public static function descriptionStartSql(SqlHelper $helper): string
	{
		return 'CASE WHEN %s = ' . \CCrmContentType::Html
			. ' THEN ' . $helper->getSubstrFunction('%s', 1, ActivityTitle::HTML_PARSE_LIMIT + 1)
			. ' ELSE ' . $helper->getSubstrFunction('%s', 1, ActivityTitle::TEXT_PARSE_LIMIT + 1)
			. ' END';
	}

	private static function readSettings(array $ids): array
	{
		// The result of CCrmActivity unserializes SETTINGS
		$result = \CCrmActivity::GetList(
			[],
			['@ID' => $ids, 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', 'SETTINGS'],
		);

		$settings = [];
		while ($row = $result->Fetch())
		{
			$settings[(int)$row['ID']] = is_array($row['SETTINGS'] ?? null) ? $row['SETTINGS'] : [];
		}

		return $settings;
	}
}
