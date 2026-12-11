<?php

namespace Bitrix\Crm\Entity;

class CommentsResult extends \CDBResult
{
	private string $tableName;

	/**
	 * @param mixed $result
	 * @param string $tableName
	 */
	public function __construct(mixed $result = null, string $tableName = '')
	{
		parent::__construct($result);
		$this->tableName = $tableName;
	}

	public function Fetch()
	{
		$row = parent::Fetch();
		if (is_array($row) && array_key_exists('COMMENTS', $row) && is_string($row['COMMENTS']))
		{
			$row['COMMENTS'] = CommentsStorage::decode($row['COMMENTS'], $this->tableName);
		}

		return $row;
	}
}
