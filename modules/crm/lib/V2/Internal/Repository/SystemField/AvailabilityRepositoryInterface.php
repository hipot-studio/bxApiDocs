<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldKey;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Result;

/**
 * Access to the stored availability of system fields. An implementation hides the ORM model
 * ({@see \Bitrix\Crm\V2\Internal\Model\SystemField\FieldAvailabilityTable}) and speaks
 * {@see AvailabilityRule} only.
 *
 * The storage knows its rows and nothing else. It does not know the reader, does not decide which
 * pipeline a rule is effective in and does not cache what it returns: assembling the effective rule
 * out of these rows and remembering it belongs to
 * {@see \Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService}.
 *
 * $categoryId is the stored value and not the level of a caller: the "all pipelines" level is
 * {@see AvailabilityRule::CATEGORY_ID_ALL} and a caller passing an optional pipeline resolves it to
 * that constant itself, so that a single meaning of the value lives inside the storage layer.
 *
 * A field nobody configured is an empty set, not an error.
 *
 * @internal
 */
interface AvailabilityRepositoryInterface
{
	/**
	 * Every rule of the listed pipelines, in one query. The caller lists the pipelines it needs
	 * together with {@see AvailabilityRule::CATEGORY_ID_ALL} when it wants the inherited level as well:
	 * the storage returns what it stores and never adds that level on its own.
	 *
	 * @param int[] $categoryIds
	 * @return AvailabilityRule[]
	 */
	public function getRules(EntityType $entityType, array $categoryIds, string $permissionId): array;

	/**
	 * Whether the entity type has any setting at all - the cheap check that lets a reader skip the
	 * per-reader work entirely.
	 */
	public function hasAnyRule(EntityType $entityType): bool;

	/**
	 * Makes $accessCodes the whole set of addressees of one field in one pipeline along one permission
	 * axis: codes that are no longer there are removed, and the ones left keep the rows they already
	 * have. An empty set removes every row of that address, which is what a reset is.
	 *
	 * The write is not made atomic here - the transaction belongs to the calling scenario
	 * ({@see \Bitrix\Crm\V2\Internal\Service\Category\Handler\AbstractCategoryCommandHandler::writeInTransaction()}
	 * is the pattern). The first iteration stores permitting rows only; the value "no" of
	 * {@see \Bitrix\Main\Access\Permission\PermissionDictionary} is reserved, and when forbidding rules
	 * are asked for, they arrive as an argument of this method rather than as a change of the schema.
	 *
	 * @param string[] $accessCodes
	 */
	public function replaceRules(
		SystemFieldKey $key,
		int $categoryId,
		string $permissionId,
		array $accessCodes,
	): Result;

	/**
	 * Removes every rule of one field in one pipeline along one permission axis. A field that was never
	 * configured is the wanted state too, so a caller may ask for it repeatedly.
	 */
	public function deleteRules(SystemFieldKey $key, int $categoryId, string $permissionId): void;

	/**
	 * Removes the rules one field holds in pipelines of its own along one permission axis - every pipeline of
	 * the entity type, and the level {@see AvailabilityRule::CATEGORY_ID_ALL} left as it is. It is what a
	 * write of the level takes off, so that every pipeline follows the level.
	 */
	public function deleteRulesOfPipelines(SystemFieldKey $key, string $permissionId): void;

	/**
	 * Removes every rule of one pipeline of an entity type, for a pipeline that is being deleted.
	 * {@see AvailabilityRule::CATEGORY_ID_ALL} is a pipeline like any other here: it is what a caller
	 * passes when the level itself is what has to go.
	 */
	public function deleteByCategory(EntityType $entityType, int $categoryId): void;

	/**
	 * Removes every rule of an entity type, for an entity type that is being deleted.
	 */
	public function deleteByEntityType(EntityType $entityType): void;

	/**
	 * Removes every rule addressed to the listed access codes, for an addressee that stopped existing -
	 * a dismissed employee, a deleted node of the company structure.
	 *
	 * The entity type is deliberately not part of the address here, unlike in every method above: an
	 * addressee is gone from the portal and not from one entity type, and a purge told to walk the types
	 * would have to list the dynamic ones as well - the next type added would be the one it misses. The
	 * index of the table is on `ACCESS_CODE` alone, so the whole cut is what it covers.
	 *
	 * A code nobody configured is a legal request: the caller is a deletion, and a deletion is not
	 * obliged to know whether the addressee it removes was ever addressed by a setting.
	 *
	 * The service code of a lifted restriction is never removed, whatever the list holds: it is not an
	 * addressee and cannot stop existing.
	 *
	 * @param string[] $accessCodes
	 */
	public function deleteByAccessCodes(array $accessCodes): void;
}
