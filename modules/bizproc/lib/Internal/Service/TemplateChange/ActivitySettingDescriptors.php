<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\Entity\Activity\SettingDescriptor;
use Bitrix\Bizproc\Internal\Service\Activity\ActivityPropertyPassports;
use Bitrix\Bizproc\Public\Activity\Interface\HistorySettingTitlesProvider;

final class ActivitySettingDescriptors
{
	/**
	 * Named parts of a block of their own, so they are not settings of it.
	 */
	private const SERVICE_PROPERTIES = ['Title', 'EditorComment'];

	/**
	 * @var array<string, array<string, SettingDescriptor>>
	 */
	private array $cache = [];

	public function __construct(private readonly array $documentType)
	{}

	/**
	 * @return array<string, SettingDescriptor>
	 */
	public function get(string $activityType): array
	{
		return $this->cache[$activityType] ??= $this->read($activityType);
	}

	/**
	 * @return array<string, array{Name: string, Type?: string, Options?: array}> the map of an activity
	 *     declaring its settings for the history only, see {@see HistorySettingTitlesProvider}
	 */
	public static function readProviderMap(string $activityType): array
	{
		try
		{
			if (!\CBPRuntime::getRuntime()->includeActivityFile($activityType))
			{
				return [];
			}

			$className = 'CBP' . (str_starts_with($activityType, 'CBP') ? substr($activityType, 3) : $activityType);
			if (!is_subclass_of($className, HistorySettingTitlesProvider::class))
			{
				return [];
			}

			$map = [];
			foreach ($className::getHistorySettingTitles() as $key => $setting)
			{
				$map[$key] = is_array($setting) ? $setting : ['Name' => $setting];
			}

			return $map;
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function read(string $activityType): array
	{
		return self::readDescriptors(self::readProviderMap($activityType)) + ActivityPropertyPassports::read(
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
				$titles[$key] = SettingDescriptor::fromField($title, $field);
			}
		}

		return $titles;
	}
}
