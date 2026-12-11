<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

/**
 * The user's last submitted search rule, one per user and entity type — not a named template
 * ({@see SearchTemplateRepository}), which the user has to save on purpose. `CUserOptions` is the
 * module's established fit for a small, silently-kept per-user preference (see
 * `crm.entity.product.list/class.php`, e.g. `new.row.position`), so this is a thin wrapper over it
 * rather than a table of its own: nothing here needs a schema, an index or a migration.
 */
final class RuleMemoryRepository
{
	private const CATEGORY = 'crm.duplicate.search';

	/** @return array|null the stored DTO-01 array, as it was saved; null when nothing was ever remembered */
	public function get(int $userId, int $entityTypeId): ?array
	{
		$value = \CUserOptions::GetOption(self::CATEGORY, $this->optionName($entityTypeId), null, $userId);

		return is_array($value) ? $value : null;
	}

	/** @param array $rule DTO-01, already validated by the caller */
	public function save(int $userId, int $entityTypeId, array $rule): void
	{
		\CUserOptions::SetOption(self::CATEGORY, $this->optionName($entityTypeId), $rule, false, $userId);
	}

	/** Support for cleanup, kept alongside get()/save() rather than duplicated by every caller that needs it. */
	public function forget(int $userId, int $entityTypeId): void
	{
		\CUserOptions::DeleteOption(self::CATEGORY, $this->optionName($entityTypeId), false, $userId);
	}

	private function optionName(int $entityTypeId): string
	{
		return 'rule.' . $entityTypeId;
	}
}

