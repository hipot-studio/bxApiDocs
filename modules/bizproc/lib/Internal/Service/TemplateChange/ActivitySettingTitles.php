<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Internal\Entity\Activity\SettingDescriptor;

final class ActivitySettingTitles
{
	private const SERVICE_PROPERTIES = ['Title', 'EditorComment'];

	private readonly ActivitySettingDescriptors $descriptors;

	/** @var array<string, array<string, string>> */
	private array $titles = [];

	public function __construct(array $documentType, ?ActivitySettingDescriptors $descriptors = null)
	{
		$this->descriptors = $descriptors ?? new ActivitySettingDescriptors($documentType);
	}

	/**
	 * Document fields dictionaries are named per field by {@see DocumentFieldSettings}, ahead of the provider.
	 *
	 * @return array<string, string>
	 */
	public function get(string $activityType): array
	{
		return $this->titles[$activityType] ??= $this->readDeclaredTitles($activityType);
	}

	public function titleOf(string $activityType, string $propertyKey): string
	{
		return $this->get($activityType)[$propertyKey] ?? $propertyKey;
	}

	private function readDeclaredTitles(string $activityType): array
	{
		$passportTitles = self::readTitles(array_map(
			static fn(SettingDescriptor $descriptor): array => [
				'Name' => $descriptor->title,
				'HistoryProperties' => $descriptor->historyProperties,
				'Hidden' => $descriptor->hidden,
			],
			$this->descriptors->get($activityType),
		));

		return $passportTitles + self::readProviderTitles($activityType);
	}

	private static function readProviderTitles(string $activityType): array
	{
		return self::readTitles(ActivitySettingDescriptors::readProviderMap($activityType));
	}

	private static function readTitles(mixed $map): array
	{
		$titles = [];
		$aliases = [];
		$conflicts = [];
		foreach (is_array($map) ? $map : [] as $key => $field)
		{
			$title = is_array($field) ? ($field['Name'] ?? null) : null;

			$isSetting =
				is_string($key)
				&& !in_array($key, self::SERVICE_PROPERTIES, true)
				&& is_string($title)
				&& !\CBPHelper::isEmptyValue($title)
			;
			if ($isSetting)
			{
				$hidden = ($field['Hidden'] ?? null) === true || ($field['Settings']['Hidden'] ?? null) === true;
				$titles[$key] = $title;

				$linkedKeys = $field['HistoryProperties'] ?? null;
				if ($hidden || trim($title) === '' || !self::isValidHistoryProperties($linkedKeys))
				{
					continue;
				}

				foreach (array_unique($linkedKeys) as $linkedKey)
				{
					if (in_array($linkedKey, self::SERVICE_PROPERTIES, true))
					{
						continue;
					}

					if (isset($aliases[$linkedKey]) && $aliases[$linkedKey] !== $title)
					{
						$conflicts[$linkedKey] = true;
					}
					$aliases[$linkedKey] = $title;
				}
			}
		}

		foreach ($aliases as $key => $title)
		{
			if (isset($conflicts[$key]))
			{
				unset($titles[$key]);
			}
			else
			{
				$titles[$key] = $title;
			}
		}

		return $titles;
	}

	private static function isValidHistoryProperties(mixed $keys): bool
	{
		if (!is_array($keys) || !array_is_list($keys) || $keys === [])
		{
			return false;
		}

		foreach ($keys as $key)
		{
			if (!is_string($key) || trim($key) === '')
			{
				return false;
			}
		}

		return true;
	}
}
