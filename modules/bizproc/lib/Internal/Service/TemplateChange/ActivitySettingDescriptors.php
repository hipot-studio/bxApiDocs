<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\Service\Activity\ActivityPropertyPassports;

final class ActivitySettingDescriptors
{
	/**
	 * Named parts of a block of their own, so they are not settings of it.
	 */
	private const SERVICE_PROPERTIES = ['Title', 'EditorComment'];

	/**
	 * @var array<string, array<string, array{
	 *     title: string, visibility?: mixed, historyProperties?: mixed, hidden?: bool
	 * }>>
	 */
	private array $cache = [];

	public function __construct(private readonly array $documentType)
	{}

	/**
	 * @return array<string, array{title: string, visibility?: mixed, historyProperties?: mixed, hidden?: bool}>
	 */
	public function get(string $activityType): array
	{
		return $this->cache[$activityType] ??= $this->read($activityType);
	}

	private function read(string $activityType): array
	{
		return ActivityPropertyPassports::read(
			$activityType,
			$this->documentType,
			static fn(mixed $map): array => self::readDescriptors($map),
		);
	}

	private static function readDescriptors(mixed $map): array
	{
		$titles = [];
		foreach (is_array($map) ? $map : [] as $key => $field)
		{
			$title = is_array($field) ? ($field['Name'] ?? null) : null;

			$isSetting
				= is_string($key)
				&& !in_array($key, self::SERVICE_PROPERTIES, true)
				&& is_string($title)
				&& !\CBPHelper::isEmptyValue($title);
			if ($isSetting)
			{
				$titles[$key] = ['title' => $title];
				if (array_key_exists('HistoryProperties', $field))
				{
					$titles[$key]['historyProperties'] = $field['HistoryProperties'];
					$titles[$key]['hidden']
						= ($field['Hidden'] ?? null) === true || ($field['Settings']['Hidden'] ?? null) === true;
				}

				if (array_key_exists('Visibility', $field))
				{
					$titles[$key]['visibility'] = $field['Visibility'];
				}
			}
		}

		return $titles;
	}
}
