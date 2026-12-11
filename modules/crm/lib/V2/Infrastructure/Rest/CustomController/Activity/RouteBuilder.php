<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Activity;

use Bitrix\Crm\Feature\RestV3CrudDeal;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\ActivityBindingDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\ActivityDto;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Activity\TodoActivityDto;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Main\Localization\Loc;

/**
 * The routes of the activities in the context of an entity type: `crm.<entity>.activity.<action>` for
 * Lead, Deal, Contact, Company, Quote, SmartInvoice and SmartDocument and for every smart process of the
 * portal. The reading is served by
 * {@see EntityActivity}: one activity by `get`, the page of the activities of one object by `list`; the writing by
 * {@see EntityActivityLifecycle}: `delete`, `complete` and `uncomplete`. The to-dos of Lead, Deal, Contact, Company
 * and of every smart process are served by {@see EntityActivityTodo} as `crm.<entity>.activity.todo.<action>`.
 *
 * The global writing methods of the activities, `crm.activity.delete|complete|uncomplete` and
 * `crm.activity.binding.*`, are built here too, by {@see self::buildGlobalRoutes()}, behind the same feature.
 *
 * Smart processes come and go with the portal, so the family is built from the actual composition of the
 * types, the way {@see \Bitrix\Crm\V2\Infrastructure\Rest\CustomController\Category\RouteBuilder} builds its
 * own. The walk reads the map of types that is already cached and makes no query per type.
 */
class RouteBuilder
{
	/**
	 * The feature the whole family is behind, named next to the routes so that the gate is keyed by the
	 * very names this builder returns: a route missing from the gate would stay open on every portal.
	 *
	 * @var class-string<\Bitrix\Crm\Feature\BaseFeature>
	 */
	public const FEATURE = RestV3CrudDeal::class;

	/**
	 * The item types with a static route; any smart process is served by a route of its own. The one list
	 * {@see EntityActivity} answers by too, so that no published route is refused by its controller.
	 *
	 * @var int[]
	 */
	public const STATIC_ENTITY_TYPE_IDS = [
		EntityType::LEAD,
		EntityType::DEAL,
		EntityType::CONTACT,
		EntityType::COMPANY,
		EntityType::QUOTE,
		EntityType::SMART_INVOICE,
		EntityType::SMART_DOCUMENT,
	];

	/**
	 * The last segment of the name of a method => the action of {@see EntityActivity} serving it.
	 *
	 * @var array<string, string>
	 */
	private const ACTIONS = [
		'get' => 'get',
		'list' => 'list',
	];

	/**
	 * The last segment of the name of a method => the action of {@see EntityActivityLifecycle} serving it.
	 *
	 * @var array<string, string>
	 */
	private const LIFECYCLE_ACTIONS = [
		'delete' => 'delete',
		'complete' => 'complete',
		'uncomplete' => 'uncomplete',
	];

	/**
	 * The item types whose to-dos have a static route `crm.<entity>.activity.todo.*`; any smart process is served
	 * by a route of its own. The one list {@see EntityActivityTodo} answers by too.
	 *
	 * @var int[]
	 */
	public const TODO_ENTITY_TYPE_IDS = [
		EntityType::LEAD,
		EntityType::DEAL,
		EntityType::CONTACT,
		EntityType::COMPANY,
	];

	/**
	 * The last segment of the name of a `crm.<entity>.activity.todo.*` method => the action of
	 * {@see EntityActivityTodo} serving it.
	 *
	 * @var array<string, string>
	 */
	private const TODO_ACTIONS = [
		'add' => 'add',
		'update' => 'update',
		'get' => 'get',
		'list' => 'list',
	];

	/**
	 * The last segment of the name of a `crm.activity.binding.*` method => the action of {@see ActivityBinding}.
	 *
	 * @var array<string, string>
	 */
	private const BINDING_ACTIONS = [
		'bind' => 'bind',
		'unbind' => 'unbind',
		'move' => 'move',
		'list' => 'list',
	];

	/** The tool set of MCP the global methods of the activities belong to. */
	private const GLOBAL_TOOL_SET_CODE = 'crm_rest_v3_activity';

	/** The scopes every writing route is registered with, the ones of the reading. */
	private const WRITE_SCOPES = ['crm'];

	/**
	 * @return array<string, array> The full name of a method => its route config.
	 */
	public function buildRoutes(): array
	{
		$routes = [];

		foreach (self::STATIC_ENTITY_TYPE_IDS as $entityTypeId)
		{
			$this->addRoutesOfEntityType($routes, EntityType::fromId($entityTypeId));
		}

		foreach ($this->getSmartProcessEntityTypeIds() as $entityTypeId)
		{
			$this->addRoutesOfEntityType($routes, EntityType::smartProcess($entityTypeId));
		}

		return $routes;
	}

	/**
	 * The writing methods of the activities that are named without an entity type: an activity by its identifier
	 * whatever it is bound to, and the bindings of one activity.
	 *
	 * @return array<string, array> The full name of a method => its route config.
	 */
	public function buildGlobalRoutes(): array
	{
		$routes = [];
		foreach (self::LIFECYCLE_ACTIONS as $segment => $action)
		{
			$routes['crm.activity.' . $segment] = $this->buildGlobalRoute(
				ActivityLifecycle::class,
				$action,
				ActivityDto::class,
				'CRM_V2_REST_ACTIVITY_MCP_' . mb_strtoupper($action),
			);
		}

		foreach (self::BINDING_ACTIONS as $segment => $action)
		{
			$routes['crm.activity.binding.' . $segment] = $this->buildGlobalRoute(
				ActivityBinding::class,
				$action,
				ActivityBindingDto::class,
				'CRM_V2_REST_ACTIVITY_MCP_BINDING_' . mb_strtoupper($action),
			);
		}

		return $routes;
	}

	/**
	 * The smart processes of the portal, filtered as the routes of their items are.
	 *
	 * @return int[]
	 */
	protected function getSmartProcessEntityTypeIds(): array
	{
		$entityTypeIds = [];
		foreach ($this->getDynamicEntityTypeIds() as $entityTypeId)
		{
			if (
				$entityTypeId !== null
				&& EntityType::isValid($entityTypeId)
				&& EntityType::isPossibleSmartProcessTypeId($entityTypeId)
			)
			{
				$entityTypeIds[] = $entityTypeId;
			}
		}

		return $entityTypeIds;
	}

	/**
	 * @return array<int|null> The types of the map of types as they are, not filtered yet.
	 */
	protected function getDynamicEntityTypeIds(): array
	{
		$entityTypeIds = [];
		foreach (Container::getInstance()->getDynamicTypesMap()->getTypesCollection() as $type)
		{
			$entityTypeId = $type->getEntityTypeId();
			$entityTypeIds[] = $entityTypeId === null ? null : (int)$entityTypeId;
		}

		return $entityTypeIds;
	}

	/**
	 * The segment of the name spelled as in the category family: the code of the type for a smart process,
	 * the lower case the other `crm.<entity>.*` methods are published under for the rest.
	 */
	private function getEntityTypeSegment(EntityType $entityType): string
	{
		$code = (string)$entityType->getCode();

		return $entityType->isSmartProcess() ? $code : mb_strtolower($code);
	}

	/**
	 * @param array<string, array> $routes
	 */
	private function addRoutesOfEntityType(array &$routes, EntityType $entityType): void
	{
		$entitySegment = $this->getEntityTypeSegment($entityType);
		$prefix = 'crm.' . $entitySegment . '.activity';
		$toolSetCode = $entityType->isSmartProcess()
			? 'crm_rest_v3_smart_process'
			: match ($entityType->getId())
			{
				EntityType::LEAD => 'crm_rest_v3_lead',
				EntityType::DEAL => 'crm_rest_v3_deal',
				EntityType::CONTACT => 'crm_rest_v3_contact',
				EntityType::COMPANY => 'crm_rest_v3_company',
				EntityType::QUOTE => 'crm_rest_v3_quote',
				EntityType::SMART_INVOICE => 'crm_rest_v3_smart_invoice',
				// no tool set of the smart document's own: its activities go with the global ones
				EntityType::SMART_DOCUMENT => 'crm_rest_v3_activity',
			};

		foreach (self::ACTIONS as $segment => $action)
		{
			$routes[$prefix . '.' . $segment] = [
				'controller' => EntityActivity::class,
				'method' => $action,
				'dtoFqcn' => ActivityDto::class,
				'entityTypeId' => $entityType->getId(),
				'scopes' => EntityActivity::SCOPES,
				'mcp' => [
					'export' => true,
					'toolSetCode' => $toolSetCode,
					'descriptionOverride' => $this->describeAction($action, $entitySegment),
				],
			];
		}

		foreach (self::LIFECYCLE_ACTIONS as $segment => $action)
		{
			$description = (string)Loc::getMessage(
				'CRM_V2_REST_ACTIVITY_MCP_CONTEXT_' . mb_strtoupper($action),
				['#ENTITY#' => $entitySegment],
			);
			$routes[$prefix . '.' . $segment] = [
				'controller' => EntityActivityLifecycle::class,
				'method' => $action,
				'dtoFqcn' => ActivityDto::class,
				'entityTypeId' => $entityType->getId(),
				'scopes' => self::WRITE_SCOPES,
				'mcp' => ActionMcpMetadata::of(EntityActivityLifecycle::class, $action, $toolSetCode, $description),
			];
		}

		if (!$entityType->isSmartProcess() && !in_array($entityType->getId(), self::TODO_ENTITY_TYPE_IDS, true))
		{
			return;
		}

		foreach (self::TODO_ACTIONS as $segment => $action)
		{
			$description = (string)Loc::getMessage(
				'CRM_V2_REST_ACTIVITY_MCP_CONTEXT_TODO_' . mb_strtoupper($action),
				['#ENTITY#' => $entitySegment],
			);
			$routes[$prefix . '.todo.' . $segment] = [
				'controller' => EntityActivityTodo::class,
				'method' => $action,
				'dtoFqcn' => TodoActivityDto::class,
				'entityTypeId' => $entityType->getId(),
				'scopes' => self::WRITE_SCOPES,
				'mcp' => ActionMcpMetadata::of(EntityActivityTodo::class, $action, $toolSetCode, $description),
			];
		}
	}

	/**
	 * @param class-string $controllerFqcn
	 * @param class-string $dtoFqcn
	 */
	private function buildGlobalRoute(
		string $controllerFqcn,
		string $action,
		string $dtoFqcn,
		string $descriptionCode,
	): array
	{
		$description = (string)Loc::getMessage($descriptionCode);

		return [
			'controller' => $controllerFqcn,
			'method' => $action,
			'dtoFqcn' => $dtoFqcn,
			'scopes' => self::WRITE_SCOPES,
			'mcp' => ActionMcpMetadata::of($controllerFqcn, $action, self::GLOBAL_TOOL_SET_CODE, $description),
		];
	}

	/**
	 * What the tool of MCP is told about a route. The list carries its whole contract: a tool is called by its
	 * description alone.
	 */
	private function describeAction(string $action, string $entitySegment): string
	{
		return match ($action)
		{
			'get' => "Get an activity linked to CRM {$entitySegment} by identifier.",
			'list' => "List the activities linked to one CRM {$entitySegment}. " . EntityActivity::LIST_DESCRIPTION,
		};
	}
}
