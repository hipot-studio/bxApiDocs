<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Controller;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityLevel;
use Bitrix\Crm\V2\Internal\Entity\SystemField\SystemFieldError;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\ResetAvailabilityCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\Command\SaveAvailabilityCommand;
use Bitrix\Crm\V2\Internal\Service\SystemField\Handler\ResetAvailabilityCommandHandler;
use Bitrix\Crm\V2\Internal\Service\SystemField\Handler\SaveAvailabilityCommandHandler;
use Bitrix\Crm\V2\Internal\Service\SystemField\CompositeFieldRegistry;
use Bitrix\Crm\V2\Internal\Service\SystemField\FieldNameMap;
use Bitrix\Crm\V2\Internal\Service\SystemField\SurfaceAvailability;
use Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldRegistry;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Result;

/**
 * Writes and takes off the availability of one system field, for the form the administrator sets it in
 * (API-11).
 *
 * Nothing is decided here. The transport is parsed - which pipeline the request addresses and which
 * addressees it carries - and the command of the setting is called; every refusal is made by the guard
 * of the write (API-07) and travels as the code of one {@see SystemFieldError}. A permission gate of
 * its own in front of the action would answer in a vocabulary of its own and would become the second
 * place the right of the administrator is decided in - which is the mistake of the older controller of
 * the settings of a field ({@see \Bitrix\Crm\Controller\FieldAttribute}: the right is asked without the
 * pipeline, and the scope of the setting is taken from the client as it came).
 *
 * A successful write answers with the answer of the command - the addressees in force after it, the
 * pipeline it was written for and whether the setting was taken off - so the form redraws its item by
 * what the server stored and not by what the browser sent.
 */
final class SystemFieldAvailability extends Controller
{
	private const SCOPE_LEVELS = [
		SurfaceAvailability::SCOPE_LEVEL_ALL,
		SurfaceAvailability::SCOPE_LEVEL_CATEGORY,
	];

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();

		$prefilters = [
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			// an internal setting of the field configurator: the controllers of crm are published to REST
			// as well, so an action left without a scope of its own is reachable by an application
			new ActionFilter\Scope(ActionFilter\Scope::NOT_REST),
		];

		$configureActions['saveConfiguration'] = ['+prefilters' => $prefilters];
		$configureActions['resetConfiguration'] = ['+prefilters' => $prefilters];

		return $configureActions;
	}

	/**
	 * $accessCodes and $categoryId are left untyped because both carry "nothing" as a value of their
	 * own: the addressees arrive as `false` or as an empty array when the setting is taken off, and the
	 * pipeline is absent when the level of all pipelines is meant. A form-encoded request spells those
	 * as `'false'` and `''`, and the engine binds an argument in the shape it arrived in, so a declared
	 * type would fail the request exactly where the contract asks for a reset.
	 *
	 * The pipeline of the write is named by the pair: the level takes no pipeline, and a request asking
	 * for one pipeline has to name it. A request whose pair says neither is refused instead of being
	 * read as the level - a pipeline lost on the way would otherwise silently replace the setting of
	 * every pipeline, since the level is the whole setting of the field.
	 *
	 * Contacts and companies have no level ({@see AvailabilityLevel}): the level asked for explicitly is
	 * refused, and a category named by no identifier is their default category, which the command
	 * resolves, while an identifier that is no number is refused like the one of a deal. The cases are told
	 * apart here, before the level becomes a missing category on its way to the command.
	 */
	public function saveConfigurationAction(
		int $entityTypeId,
		string $fieldName,
		$accessCodes = null,
		$categoryId = null,
		string $scopeLevel = '',
	): ?array
	{
		$entityType = $this->resolveEntityType($entityTypeId);
		if ($entityType === null)
		{
			return $this->refuse(SystemFieldError::FIELD_UNKNOWN);
		}

		if (!in_array($scopeLevel, self::SCOPE_LEVELS, true))
		{
			return $this->refuse(SystemFieldError::CATEGORY_NOT_IN_ENTITY_TYPE);
		}

		$hasLevelAll = AvailabilityLevel::hasLevelAll($entityType);
		if ($scopeLevel === SurfaceAvailability::SCOPE_LEVEL_ALL && !$hasLevelAll)
		{
			return $this->refuse(SystemFieldError::CATEGORY_NOT_IN_ENTITY_TYPE);
		}

		$targetCategoryId = $scopeLevel === SurfaceAvailability::SCOPE_LEVEL_ALL
			? null
			: $this->parseCategoryId($categoryId)
		;
		if (
			$scopeLevel === SurfaceAvailability::SCOPE_LEVEL_CATEGORY
			&& $targetCategoryId === null
			&& ($hasLevelAll || !self::isCategoryIdMissing($categoryId))
		)
		{
			return $this->refuse(SystemFieldError::CATEGORY_NOT_IN_ENTITY_TYPE);
		}

		$result = (new SaveAvailabilityCommandHandler())(new SaveAvailabilityCommand(
			$entityType,
			$targetCategoryId,
			$fieldName,
			$this->parseAccessCodes($accessCodes),
		));

		return $this->answer($entityType, $fieldName, $result);
	}

	/**
	 * A reset addresses the pipeline it names, and when it names none, the level of all pipelines - or the
	 * default category of an entity type without the level, resolved by the command; such a type refuses an
	 * identifier that is no number instead of resetting its default category. Unlike
	 * a write, it needs no level of its own in the request, because there is nothing to tell apart - the
	 * whole address is the pipeline.
	 *
	 * Resetting a field nobody configured is a success and not a refusal: the form is not obliged to
	 * know the state of the storage.
	 */
	public function resetConfigurationAction(int $entityTypeId, string $fieldName, $categoryId = null): ?array
	{
		$entityType = $this->resolveEntityType($entityTypeId);
		if ($entityType === null)
		{
			return $this->refuse(SystemFieldError::FIELD_UNKNOWN);
		}

		$targetCategoryId = $this->parseCategoryId($categoryId);
		if (
			$targetCategoryId === null
			&& !self::isCategoryIdMissing($categoryId)
			&& !AvailabilityLevel::hasLevelAll($entityType)
		)
		{
			return $this->refuse(SystemFieldError::CATEGORY_NOT_IN_ENTITY_TYPE);
		}

		$result = (new ResetAvailabilityCommandHandler())(new ResetAvailabilityCommand(
			$entityType,
			$targetCategoryId,
			$fieldName,
		));

		return $this->answer($entityType, $fieldName, $result);
	}

	/**
	 * An entity type outside the set of the CRM items answers the way an unknown field does: no field of
	 * such a type is inside the border of the setting, and the form has to be told that it and the server
	 * disagree about what is configurable rather than be sent looking for a right nobody is missing.
	 */
	private function resolveEntityType(int $entityTypeId): ?EntityType
	{
		return EntityType::isValid($entityTypeId) ? EntityType::fromId($entityTypeId) : null;
	}

	/**
	 * The addressees the request carries. `false`, an empty array and the spellings a form-encoded
	 * request gives them mean one thing - the setting is taken off - and an empty set is a reset for the
	 * command. Anything else is passed on as it arrived: whether an access code may be stored is decided
	 * by the guard of the write and not by the shape of the request.
	 *
	 * The parameter of the action carries no type declaration at all, the way the parameter of the same
	 * name does in the controller of the visibility of a user field. Anything else refuses the request:
	 * the binder of the engine answers false for `mixed` on every value but null, and declines a union
	 * type outright ("no support for union or intersection types"). Without a declared type the value
	 * reaches the action in the shape it arrived in, which is what the contract asks for.
	 *
	 * @return array<mixed>
	 */
	private function parseAccessCodes(mixed $accessCodes): array
	{
		if (is_array($accessCodes))
		{
			return $accessCodes;
		}

		if ($accessCodes === false || $accessCodes === 'false' || $accessCodes === null || $accessCodes === '')
		{
			return [];
		}

		return [$accessCodes];
	}

	/**
	 * The pipeline the request names, or `null` when it names none. The value standing for the level is
	 * parsed like any other number on purpose: a client sending it as a pipeline is refused by the guard,
	 * and turning it into "no pipeline" here would carry out the level-wide write it was sent instead of.
	 */
	private function parseCategoryId(mixed $categoryId): ?int
	{
		if (is_int($categoryId))
		{
			return $categoryId;
		}

		return is_string($categoryId) && preg_match('/^-?[0-9]+$/D', $categoryId) === 1 ? (int)$categoryId : null;
	}

	/**
	 * Whether the request names no category at all, as opposed to naming one that does not parse. For an
	 * entity type without the level only the first is its default category: a value that arrived and is no
	 * number is a category lost on the way, and writing it into the default category would configure the
	 * ordinary items instead of the ones of the card.
	 */
	private static function isCategoryIdMissing(mixed $categoryId): bool
	{
		return $categoryId === null || $categoryId === '';
	}

	private function refuse(SystemFieldError $error): ?array
	{
		$this->addError($error->toError());

		return null;
	}

	/**
	 * The answer of the command, together with the addressees in force for the pipeline it addressed, in the
	 * shape the card keeps them under `visibilityConfigs` (DTO-01). The command answers with what it wrote,
	 * and a reset of a pipeline writes nothing - while the pipeline goes on inheriting the level, and the form
	 * opened again without a reload has to show that and not an empty set.
	 */
	private function answer(EntityType $entityType, string $fieldName, Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		// A composite block of the card is written to all of its parts, and the form shows it by the same
		// assembly the card is built with, so the answer is read for all of them the way the card reads it.
		// The parts are resolved by the rule the guard of the write resolved them by.
		$locator = ServiceLocator::getInstance();
		$data = $result->getData();
		$canonicalNames = SurfaceAvailability::settingTargets(
			$entityType,
			$fieldName,
			$locator->get(FieldNameMap::class),
			$locator->get(SystemFieldRegistry::class),
			$locator->get(CompositeFieldRegistry::class),
		);
		$data['visibilityConfigs'] = $locator->get(SurfaceAvailability::class)->visibilityConfig(
			$entityType,
			$data['categoryId'],
			$canonicalNames !== [] ? $canonicalNames : [(string)$data['canonicalName']],
		);

		return $data;
	}
}
