<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders\Context;

use Bitrix\AiAssistant\DataProviders\History\BbCode\IdPreservingDecoder;
use Bitrix\Main\UserTable;

/**
 * Batch-loads first names for the given user IDs.
 * Returns a map of [userId => "FirstName_userId"] in name_id format,
 * stable across both chat-history prefixes and participants roster.
 */
class UserNameResolver
{
	/**
	 * @param int[] $userIds
	 * @return array<int, string>
	 */
	public function resolve(array $userIds): array
	{
		if (empty($userIds))
		{
			return [];
		}

		$result = [];
		$rows = UserTable::getList([
			'filter' => ['=ID' => $userIds],
			'select' => ['ID', 'NAME', 'LAST_NAME', 'LOGIN'],
		])->fetchAll();

		foreach ($rows as $row)
		{
			$result[(int)$row['ID']] = $this->formatNameId($row);
		}

		return $result;
	}

	private function formatNameId(array $row): string
	{
		$name = trim($row['NAME'] ?? '');
		if ($name === '')
		{
			$name = trim($row['LAST_NAME'] ?? '');
		}
		if ($name === '')
		{
			$name = trim($row['LOGIN'] ?? '');
		}
		if ($name === '')
		{
			$name = 'User';
		}
		// The name is inserted straight into history text, where the agent prompt declares a [USER=…]
		// tag a confirmed id: a profile name shaped like one would name anybody without a single check.
		$name = IdPreservingDecoder::defuseResidualTags($name);
		// Replace spaces with underscores to keep the name_id format compact
		$name = preg_replace('/\s+/', '_', $name);

		return "{$name}_{$row['ID']}";
	}
}
