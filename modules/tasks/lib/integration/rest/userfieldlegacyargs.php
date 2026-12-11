<?php
/**
 * Argument sanitizers for the legacy "task.item.userfield.*" rest methods.
 *
 * This class is for internal use only, not a part of public API.
 * It can be changed at any time without notification.
 *
 * @access private
 */

namespace Bitrix\Tasks\Integration\Rest;

/**
 * CTaskRestService::__callStatic() hands raw query values to the method positionally, so any argument
 * can carry an arbitrary nested structure built by the client from the query string. The legacy core
 * behind these methods is not defensive about it: CUserTypeEntity::GetList() skips array values while
 * reading the filter, but reads the sort order with strtoupper(), which is a TypeError on PHP 8 — a
 * plain "?ORDER[ID][]=ASC" answered 500 (mantis 259143).
 *
 * The rest contract for these arguments has never been written down anywhere, so every earlier fix
 * patched a single call shape and left the next one open. This class keeps the contract in one place
 * instead: pure functions, no state, no core calls, covered by unit tests.
 */
final class UserFieldLegacyArgs
{
	private function __construct()
	{
	}

	/**
	 * Narrows a raw "order" argument down to what CUserTypeEntity::GetList() accepts: a map of a field
	 * name to a sort direction, both strings. Anything else is dropped rather than repaired, so the
	 * legacy code never sees a value it cannot read.
	 *
	 * Direction values are not validated against ASC/DESC on purpose: the core already treats every
	 * other string as DESC, and tightening that here would silently change the answer for the clients
	 * relying on it today.
	 */
	public static function filterGetListOrder(mixed $order): array
	{
		if (!is_array($order))
		{
			return [];
		}

		$result = [];

		foreach ($order as $field => $direction)
		{
			if (!is_string($field) || $field === '' || !is_string($direction))
			{
				continue;
			}

			$result[$field] = $direction;
		}

		return $result;
	}
}
