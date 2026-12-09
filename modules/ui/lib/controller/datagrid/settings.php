<?php

namespace Bitrix\UI\Controller\DataGrid;

use Bitrix\Main;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Web\Json;
use Bitrix\UI\DataGrid\LegacyUserSettings;
use Bitrix\UI\DataGrid\UserSettings;

/**
 * The settings a user keeps in a grid: ui.datagrid.settings.get, .save and .reset. A grid of any module or page
 * keeps them here by its id, whatever its rows come from.
 */
final class Settings extends Main\Engine\Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
			new ActionFilter\CloseSession(),
		];
	}

	/**
	 * @param array $legacyGrid the grid of main.ui.grid to carry the settings of the user over from, once:
	 *   its id, the map of its columns and the columns of this grid with the ones that sort and the hidden ones
	 */
	public function getAction(string $gridId, array $legacyGrid = []): ?array
	{
		try
		{
			if (!empty($legacyGrid))
			{
				LegacyUserSettings::migrateColumns(
					is_string($legacyGrid['id'] ?? null) ? $legacyGrid['id'] : '',
					$gridId,
					self::toArray($legacyGrid['columns'] ?? []),
					self::toArray($legacyGrid['sortable'] ?? []),
					self::toArray($legacyGrid['hidden'] ?? []),
					self::toArray($legacyGrid['columnMap'] ?? []),
				);
			}

			return ['settings' => UserSettings::get($gridId)];
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage()));

			return null;
		}
	}

	/**
	 * @param string $settings the settings as JSON: a page that is being left sends them as a form field
	 */
	public function saveAction(string $gridId, string $settings): ?array
	{
		try
		{
			$decoded = Json::decode($settings);

			return ['settings' => UserSettings::save($gridId, is_array($decoded) ? $decoded : [])];
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage()));

			return null;
		}
	}

	public function resetAction(string $gridId): ?array
	{
		try
		{
			UserSettings::reset($gridId);

			return ['settings' => null];
		}
		catch (Main\ArgumentException $exception)
		{
			$this->addError(new Main\Error($exception->getMessage()));

			return null;
		}
	}

	/**
	 * An array the request gave, or an empty one for anything else: the helper checks what is in it.
	 */
	private static function toArray(mixed $value): array
	{
		return is_array($value) ? $value : [];
	}
}
