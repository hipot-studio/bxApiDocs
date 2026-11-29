<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Placement;

use Bitrix\BIConnector\Internal\Operation\Builder\FailureCode;
use Bitrix\BIConnector\Internal\Operation\Builder\Refusal;
use Bitrix\Main\Result;

final class PlacementCommand
{
	private function __construct(
		public readonly int $dashboardId,
		public readonly ?array $groupIds,
		public readonly ?array $membership,
		public readonly ?array $scopeSelection,
	)
	{
	}

	public static function fromArray(array $input): Result
	{
		$invalid = static fn(): Result => Refusal::error(FailureCode::InvalidArgument, 'Invalid placement arguments.');
		$id = $input['dashboardId'] ?? null;
		if (!is_int($id) || $id <= 0)
		{
			return $invalid();
		}
		$groups = $membership = $scopes = null;
		foreach (['groupIds', 'membership', 'scopeSelection'] as $field)
		{
			if (array_key_exists($field, $input) && !is_array($input[$field]))
			{
				return $invalid();
			}
		}
		if (isset($input['groupIds'], $input['membership']))
		{
			return $invalid();
		}
		if (isset($input['groupIds']))
		{
			if (!array_is_list($input['groupIds']))
			{
				return $invalid();
			}
			foreach ($input['groupIds'] as $groupId)
			{
				if (!is_int($groupId) || $groupId <= 0)
				{
					return $invalid();
				}
			}
			$groups = array_values(array_unique($input['groupIds']));
			sort($groups, SORT_NUMERIC);
		}
		if (isset($input['membership']))
		{
			$membership = $input['membership'];
			if (!is_int($membership['groupId'] ?? null) || $membership['groupId'] <= 0
				|| !in_array($membership['action'] ?? null, ['add', 'remove'], true))
			{
				return $invalid();
			}
			$membership = ['groupId' => $membership['groupId'], 'action' => $membership['action']];
		}
		if (isset($input['scopeSelection']))
		{
			$scopes = $input['scopeSelection'];
			if (!in_array($scopes['mode'] ?? null, ['groups', 'explicit'], true))
			{
				return $invalid();
			}
			if ($scopes['mode'] === 'explicit')
			{
				if (!is_int($scopes['groupId'] ?? null) || $scopes['groupId'] <= 0
					|| !is_array($scopes['codes'] ?? null) || !array_is_list($scopes['codes']))
				{
					return $invalid();
				}
				foreach ($scopes['codes'] as $code)
				{
					if (!is_string($code) || $code === '')
					{
						return $invalid();
					}
				}
				$scopes = ['mode' => 'explicit', 'groupId' => $scopes['groupId'], 'codes' => $scopes['codes']];
			}
			elseif (array_diff(array_keys($scopes), ['mode']) !== [])
			{
				return $invalid();
			}
		}
		if ($groups === null && $membership === null && $scopes === null)
		{
			return $invalid();
		}

		return (new Result())->setData(['command' => new self($id, $groups, $membership, $scopes)]);
	}
}
