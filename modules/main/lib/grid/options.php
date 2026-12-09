<?php

namespace Bitrix\Main\Grid;

use Bitrix\Main\Application;
use Bitrix\Main\Session\SessionInterface;

/**
 * Class Options of main.ui.grid
 *
 * @package Bitrix\Main\Grid
 */
class Options extends \CGridOptions
{
	/** @var string */
	protected $id;


	/**
	 * Options constructor.
	 *
	 * @param $gridId $arParams["GRID_ID"]
	 * @param array $filterPresets
	 */
	public function __construct($gridId, array $filterPresets = array())
	{
		$this->id = $gridId;
		parent::__construct($gridId, $filterPresets);

		$session = static::isAuthorized() ? null : static::getAccessibleSession();

		if ($session !== null &&
			isset($session["main.ui.grid.options"][$this->id]) &&
			is_array($session["main.ui.grid.options"][$this->id]) &&
			!empty($session["main.ui.grid.options"][$this->id]))
		{
			$this->all_options = $session["main.ui.grid.options"][$this->id];
		}
	}


	/**
	 * Gets session when it can be used. Grid options may be requested outside of a web request,
	 * for example from an agent, where the session can not be started anymore.
	 *
	 * @return (SessionInterface&\ArrayAccess)|null
	 */
	protected static function getAccessibleSession(): ?SessionInterface
	{
		$session = Application::getInstance()->getSession();

		return $session->isAccessible() ? $session : null;
	}


	/**
	 * Gets grid id
	 * @return string $arParams["GRID_ID"]
	 */
	public function getId()
	{
		return $this->id;
	}


	/**
	 * Gets $USER object
	 * @return \CUser | null
	 */
	protected static function getUser()
	{
		global $USER;
		return $USER;
	}


	/**
	 * Sets width of grid columns.
	 *
	 * The columns the user has dragged are added to the ones already stored for the current view,
	 * and a column is kept in that list only while it has a size.
	 *
	 * @param number | null $expand
	 * @param array $sizes
	 * @param string[] $resizedColumns ids of the columns the user has dragged
	 */
	public function setColumnsSizes($expand, $sizes, array $resizedColumns = [])
	{
		$columns = array();
		foreach ((array) $sizes as $name => $width)
		{
			$name  = trim($name);
			$width = is_scalar($width) ? (int) $width : 0;
			if ($name != '' && $width > 0)
				$columns[$name] = $width;
		}

		$resized = [];
		foreach (array_merge($this->getResizedColumns(), $resizedColumns) as $name)
		{
			$name = is_scalar($name) ? trim((string)$name) : '';
			if ($name !== '' && isset($columns[$name]))
			{
				$resized[$name] = $name;
			}
		}

		$this->all_options['views'][$this->currentView]['columns_sizes'] = array(
			'expand'  => is_scalar($expand) ? round((float) $expand, 8) : 1,
			'columns' => $columns,
			'resized' => array_values($resized),
		);
	}


	/**
	 * Gets ids of the columns the user has dragged in the current view
	 * @return string[]
	 */
	public function getResizedColumns(): array
	{
		$resized = $this->all_options['views'][$this->currentView]['columns_sizes']['resized'] ?? null;

		return is_array($resized) ? $resized : [];
	}


	/**
	 * Sets page size
	 * @param int $size
	 */
	public function setPageSize($size)
	{
		$size = is_scalar($size) ? (int) $size : 20;
		$size = $size >= 0 ? $size : 20;

		$this->all_options['views'][$this->currentView]['page_size'] = $size;
	}


	/**
	 * Sets custom names of grid columns
	 * @param array $names
	 */
	public function setCustomNames($names)
	{
		$this->all_options["views"]["default"]["custom_names"] = $names;
	}


	/**
	 * Resets saved expanded ids of rows
	 */
	public function resetExpandedRows()
	{
		$this->setExpandedRows();
	}


	/**
	 * Sets ids of expanded rows
	 * @param array $ids
	 */
	public function setExpandedRows($ids = array())
	{
		$session = static::getAccessibleSession();

		if ($session !== null)
		{
			$session["main.ui.grid"][$this->getId()]["expanded_rows"] = $ids;
		}
	}


	/**
	 * Gets ids of expanded rows
	 * @return array|null
	 */
	public function getExpandedRows()
	{
		$session = static::getAccessibleSession();

		return $session === null ? null : ($session["main.ui.grid"][$this->getId()]["expanded_rows"] ?? null);
	}


	/**
	 * Sets collapsed groups
	 * @param array $ids
	 */
	public function setCollapsedGroups($ids = array())
	{
		$session = static::getAccessibleSession();

		if ($session !== null)
		{
			$session["main.ui.grid"][$this->getId()]["collapsed_groups"] = is_array($ids) ? $ids : array();
		}
	}


	/**
	 * Gets ids of collapsed groups
	 * @return ?array
	 */
	public function getCollapsedGroups()
	{
		$session = static::getAccessibleSession();

		return $session === null ? null : ($session["main.ui.grid"][$this->getId()]["collapsed_groups"] ?? null);
	}


	/**
	 * Resets view settings by view id
	 * @param string $viewId
	 */
	public function resetView($viewId)
	{
		$gridId = $this->getId();
		$this->all_options["views"][$viewId] = array();
		$this->clearSessionOptions($gridId);
		$this->Save();
		parent::__construct($gridId);
	}


	/**
	 * Deletes view settings by view id
	 * @param string $viewId
	 */
	public function deleteView($viewId)
	{
		$gridId = $this->getId();
		unset($this->all_options["views"][$viewId]);
		$this->clearSessionOptions($gridId);
		$this->Save();
		parent::__construct($gridId);
	}


	/**
	 * Removes grid options stored in the session
	 * @param string $gridId
	 */
	protected function clearSessionOptions($gridId): void
	{
		$session = static::getAccessibleSession();

		if ($session !== null)
		{
			unset($session["main.interface.grid"][$gridId]);
			unset($session["main.ui.grid"][$gridId]);
		}
	}


	/**
	 * @return array
	 */
	public function getCurrentOptions()
	{
		$options = $this->getOptions();
		$currentViewId = $options["current_view"];
		return $options["views"][$currentViewId];
	}


	/**
	 * @return array
	 */
	private static function getDefaultGetSortingResult()
	{
		return array(
			"sort" => array(),
			"vars" => array(
				"by" => "by",
				"order" => "order"
			)
		);
	}


	/**
	 * Gets current grid sorting
	 * @param array $default - Default value
	 * @return array
	 */
	public function getSorting($default = array())
	{
		$result = static::getDefaultGetSortingResult();
		$result["sort"] = isset($default["sort"]) && is_array($default["sort"]) ? $default["sort"] : $result["sort"];
		$result["vars"] = isset($default["vars"]) && is_array($default["vars"]) ? $default["vars"] : $result["vars"];

		$options = $this->getCurrentOptions();

		if (!empty($options["last_sort_by"]) && !empty($options["last_sort_order"]))
		{
			$result["sort"] = array($options["last_sort_by"] => $options["last_sort_order"]);
		}

		return $result;
	}


	/**
	 * Gets current user id
	 * @return int
	 */
	protected static function getUserId()
	{
		return (int)static::getUser()?->getID();
	}


	/**
	 * Checks that current user is authorized
	 * @return bool
	 */
	protected static function isAuthorized()
	{
		return (bool)static::getUser()?->isAuthorized();
	}


	/**
	 * Saves all options
	 */
	public function save()
	{
		$gridId = $this->getId();

		if (static::isAuthorized())
		{
			\CUserOptions::setOption("main.interface.grid", $gridId, $this->all_options);
		}
		else
		{
			$session = static::getAccessibleSession();

			if ($session !== null)
			{
				$session["main.ui.grid.options"][$gridId] = $this->all_options;
			}
		}
	}


	/**
	 * Gets used columns
	 * @param array $defaultColumns
	 * @return array
	 */
	public function getUsedColumns($defaultColumns = array())
	{
		$currentOptions = $this->getCurrentOptions();

		if (isset($currentOptions["columns"]) && is_string($currentOptions["columns"]) && $currentOptions["columns"] !== "")
		{
			return explode(",", $currentOptions["columns"]);
		}

		return $defaultColumns;
	}


	/**
	 * Sets sticked columns
	 * @param string[] $columns
	 */
	public function setStickedColumns($columns = [])
	{
		$this->all_options["views"]["default"]["sticked_columns"] = is_array($columns) ? $columns : [];
	}

	/**
	 * Gets sticked columns
	 * @return string[]|null
	 */
	public function getStickedColumns()
	{
		$currentOptions = $this->getCurrentOptions();

		if (isset($currentOptions["sticked_columns"]) && is_array($currentOptions["sticked_columns"]))
		{
			return $currentOptions["sticked_columns"];
		}

		return null;
	}
}
