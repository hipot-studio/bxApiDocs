<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Controller;

use Bitrix\Crm\Feature;
use Bitrix\Crm\Feature\RestV3CrudDeal;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Settings\LeadSettings;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Item\ItemDtoGenerator;
use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Item\ItemDtoMapper;
use Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion\ConversionException;
use Bitrix\Crm\V2\Infrastructure\Rest\Request\Lead\ConvertRequest;
use Bitrix\Crm\V2\Infrastructure\Rest\Response\Lead\ConvertResponse;
use Bitrix\Crm\V2\Infrastructure\Rest\Validation\ValidValuesCache;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionParams;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionService;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\UserFieldsSyncMode;
use Bitrix\Crm\V2\Internal\Service\Item\FieldRegistry;
use Bitrix\Crm\V2\Internal\Service\Item\LegacyFieldNameResolver;
use Bitrix\Crm\V2\Internal\Service\Item\Mapper\ItemFieldMapper;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\EntityTypeSettings;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\Generator;
use Bitrix\Rest\V3\Enum\CallChannel;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Exception\FeatureNotAvailableOnCurrentPlanException;
use Bitrix\Rest\V3\Exception\MethodNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\DtoValidationException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Exception\Validation\ValidationException;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Structure\FieldsStructure;

final class Lead extends RestController
{
	private const ADMIN_ACTIONS = ['isenabled', 'enable', 'disable'];

	private const CONVERT_ACTION = 'convert';

	private const TARGET_CODES = [
		'deal' => \CCrmOwnerType::Deal,
		'contact' => \CCrmOwnerType::Contact,
		'company' => \CCrmOwnerType::Company,
	];

	/** Client bindings are set by the converter itself and by contactId and companyId of the request. */
	private const CLIENT_BINDING_FIELDS = ['contactId', 'contactsId', 'companyId', 'companiesId'];

	private const DEAL_CATEGORY_FIELD = 'categoryId';

	private const SCALAR_FIELD_TYPES = ['int', 'string', 'bool', 'float', Date::class, DateTime::class];

	private const PHRASE_PREFIX = 'CRM_V2_REST_LEAD_CONVERT_REQUEST_';

	private const FALLBACK_LANGUAGE = 'ru';

	#[McpTool(toolSetCode: 'crm_rest_v3_lead', descriptionOverride: 'Check whether leads are enabled in CRM.')]
	public function isEnabledAction(): ArrayResponse
	{
		return $this->makeResponse();
	}

	#[McpTool(toolSetCode: 'crm_rest_v3_lead', descriptionOverride: 'Enable leads in CRM.')]
	public function enableAction(): ArrayResponse
	{
		if (!RestrictionManager::getLeadsRestriction()->hasPermission())
		{
			throw new FeatureNotAvailableOnCurrentPlanException();
		}

		$this->setLeadMode(true);

		return $this->makeResponse();
	}

	#[McpTool(toolSetCode: 'crm_rest_v3_lead', descriptionOverride: 'Disable leads in CRM.')]
	public function disableAction(): ArrayResponse
	{
		$this->setLeadMode(false);

		return $this->makeResponse();
	}

	#[McpTool(
		toolSetCode: 'crm_rest_v3_lead',
		descriptionOverride: 'Convert a lead into a deal, a contact and/or a company the same way as the lead card '
			. 'does, or link an existing contact or company.',
	)]
	public function convertAction(ConvertRequest $request): ConvertResponse
	{
		$params = $this->buildConversionParams($request, (int)$this->getCurrentUser()->getId());
		$urlBuilder = self::buildEntityUrl(...);

		try
		{
			$result = (new LeadConversionService())->convert($params);
		}
		catch (LeadConversionException $refusal)
		{
			$exception = ConversionException::fromDomain($refusal, $request->id, $urlBuilder);
			// MCP passes on only the text of the error, and a retry needs the details.
			if ($exception instanceof ConversionException && $this->getCallChannel() === CallChannel::Mcp)
			{
				$exception->appendDetailsToMessage($this->getResponseLanguage());
			}

			throw $exception;
		}

		return ConvertResponse::fromResult($result, $urlBuilder);
	}

	protected function processBeforeAction(Action $action): bool
	{
		if (!parent::processBeforeAction($action))
		{
			return false;
		}

		if (!Feature::enabled(RestV3CrudDeal::class))
		{
			throw new MethodNotFoundException('crm.lead.' . $action->getName());
		}

		$actionName = strtolower($action->getName());
		// The service checks the rights of the conversion itself.
		if (
			in_array($actionName, self::ADMIN_ACTIONS, true)
			&& !Container::getInstance()->getUserPermissions((int)$this->getCurrentUser()->getId())->isCrmAdmin()
		)
		{
			throw new AccessDeniedException();
		}

		// The routes of this controller carry no DTO, and the request of the conversion is built against one.
		if ($actionName === self::CONVERT_ACTION)
		{
			$this->dtoClass ??= Generator::generateByDto((new ItemDtoGenerator())->generate(\CCrmOwnerType::Lead));
		}

		return true;
	}

	/**
	 * @throws RequestValidationException
	 */
	private function buildConversionParams(ConvertRequest $request, int $userId): LeadConversionParams
	{
		$errors = [];

		$targets = $request->entityTypeIds;
		if ($targets !== null)
		{
			if (empty($targets))
			{
				$errors[] = $this->requestError('EMPTY_TARGETS', 'entityTypeIds');
			}
			foreach ($targets as $entityTypeId)
			{
				if (!is_int($entityTypeId) || !in_array($entityTypeId, self::TARGET_CODES, true))
				{
					$errors[] = $this->requestError('UNKNOWN_TARGET', 'entityTypeIds');

					break;
				}
			}
		}

		$userFieldsSync = null;
		if ($request->userFieldsSync !== null)
		{
			$userFieldsSync = UserFieldsSyncMode::tryFrom($request->userFieldsSync);
			if ($userFieldsSync === null)
			{
				$errors[] = $this->requestError('UNKNOWN_USER_FIELDS_SYNC', 'userFieldsSync');
			}
		}

		if ($request->categoryId !== null && $request->categoryId < 0)
		{
			$errors[] = $this->requestError('INVALID_CATEGORY_ID', 'categoryId');
		}
		if ($request->contactId !== null && $request->contactId <= 0)
		{
			$errors[] = $this->requestError('INVALID_CONTACT_ID', 'contactId');
		}
		if ($request->companyId !== null && $request->companyId <= 0)
		{
			$errors[] = $this->requestError('INVALID_COMPANY_ID', 'companyId');
		}

		$overrides = [];
		foreach ($request->fields ?? [] as $code => $values)
		{
			$field = 'fields.' . $code;
			$entityTypeId = self::TARGET_CODES[$code] ?? null;
			if ($entityTypeId === null)
			{
				$errors[] = $this->requestError('UNKNOWN_FIELDS_TARGET', $field);

				continue;
			}
			if ($entityTypeId === \CCrmOwnerType::Contact && $request->contactId !== null)
			{
				$errors[] = $this->requestError('FIELDS_FOR_LINKED_CONTACT', $field);

				continue;
			}
			if ($entityTypeId === \CCrmOwnerType::Company && $request->companyId !== null)
			{
				$errors[] = $this->requestError('FIELDS_FOR_LINKED_COMPANY', $field);

				continue;
			}
			if (!is_array($values) || array_is_list($values) && !empty($values))
			{
				$errors[] = $this->requestError('FIELDS_NOT_OBJECT', $field);

				continue;
			}

			$dtoClass = Generator::generateByDto((new ItemDtoGenerator())->generate($entityTypeId));
			$fieldErrors = $this->checkOverrideFields($entityTypeId, $dtoClass, $values, $field);
			if (!empty($fieldErrors))
			{
				$errors = [...$errors, ...$fieldErrors];

				continue;
			}

			try
			{
				$overrides[$entityTypeId] = $this->mapOverrides($entityTypeId, $dtoClass, $values, $request);
			}
			catch (DtoValidationException $invalid)
			{
				$errors = [...$errors, ...$this->prefixValidationErrors($invalid, $field)];
			}
		}

		if (!empty($errors))
		{
			throw new RequestValidationException($errors);
		}

		return new LeadConversionParams(
			$request->id,
			$userId,
			$targets,
			$request->categoryId,
			$overrides,
			$userFieldsSync,
			$request->contactId,
			$request->companyId,
		);
	}

	/**
	 * Only plain fields and user fields other than files: the converter fills the composite ones itself.
	 *
	 * @param class-string<Dto> $dtoClass
	 * @return Error[]
	 */
	private function checkOverrideFields(int $entityTypeId, string $dtoClass, array $values, string $prefix): array
	{
		$dtoFields = $dtoClass::create()->getFields();

		$errors = [];
		foreach (array_keys($values) as $name)
		{
			$name = (string)$name;
			if (!isset($dtoFields[$name]))
			{
				// the parse of the DTO names the unknown field
				continue;
			}

			$field = $prefix . '.' . $name;
			if (in_array($name, self::CLIENT_BINDING_FIELDS, true))
			{
				$errors[] = $this->requestError('CLIENT_BINDING_FIELD', $field);
			}
			elseif ($entityTypeId === \CCrmOwnerType::Deal && $name === self::DEAL_CATEGORY_FIELD)
			{
				$errors[] = $this->requestError('CATEGORY_IN_FIELDS', $field);
			}
			elseif (
				$dtoFields[$name]->getRelation() !== null
				|| !in_array($dtoFields[$name]->getPropertyType(), self::SCALAR_FIELD_TYPES, true)
			)
			{
				$errors[] = $this->requestError('COMPOSITE_FIELD', $field);
			}
		}

		return $errors;
	}

	/**
	 * The values in the format of `crm.<entity>.add`, turned into the legacy names the converter takes.
	 * They are validated without the required fields of `add`: the target gets the rest from the lead,
	 * and the preflight of the conversion checks the filled entity.
	 *
	 * @param class-string<Dto> $dtoClass
	 * @return array<string, mixed>
	 */
	private function mapOverrides(int $entityTypeId, string $dtoClass, array $values, ConvertRequest $request): array
	{
		$structure = FieldsStructure::create($values, $dtoClass, $request);
		$dto = ValidValuesCache::runForRequest(
			$this->getRequest(),
			static fn(): Dto => $structure->convertToDto(),
		);

		$entityType = EntityType::fromId($entityTypeId);
		$item = (new ItemDtoMapper(EntityTypeSettings::of($entityType)))->getItemByDto($dto);
		$legacyItem = Container::getInstance()->getFactory($entityTypeId)->createItem();
		ItemFieldMapper::copyChangedToLegacy($item, $legacyItem);

		$registry = FieldRegistry::getInstance($entityType);
		$legacyNames = [];
		foreach ($item->getChangedFieldNames() as $name)
		{
			$legacyNames = [...$legacyNames, ...LegacyFieldNameResolver::resolve($name, $registry)];
		}

		return $legacyItem->getCompatibleDataForFields(array_values(array_unique($legacyNames)));
	}

	/**
	 * @return Error[]
	 */
	private function prefixValidationErrors(ValidationException $exception, string $prefix): array
	{
		$errors = [];
		foreach ($exception->output($this->getResponseLanguage())['validation'] ?? [] as $item)
		{
			$field = isset($item['field']) ? $prefix . '.' . $item['field'] : $prefix;
			$errors[] = new Error((string)$item['message'], $field);
		}

		return $errors;
	}

	private function requestError(string $code, string $field): Error
	{
		$language = $this->getResponseLanguage();
		$message = null;
		foreach ([$language, self::FALLBACK_LANGUAGE] as $languageCode)
		{
			Loc::loadLanguageFile(__FILE__, $languageCode);
			$message = Loc::getMessage(self::PHRASE_PREFIX . $code, null, $languageCode);
			if ($message !== null)
			{
				break;
			}
		}

		return new Error($message ?? $code, $field);
	}

	private static function buildEntityUrl(int $entityTypeId, int $id): ?string
	{
		return Container::getInstance()->getRouter()->getItemDetailUrl($entityTypeId, $id)?->toAbsolute()->getUri();
	}

	private function makeResponse(): ArrayResponse
	{
		return new ArrayResponse(['enabled' => LeadSettings::isEnabled()]);
	}

	private function setLeadMode(bool $enabled): void
	{
		LeadSettings::enableLead($enabled);
		\Bitrix\Main\Config\Option::set('crm', 'crm_lead_enabled_show', 'N');
	}
}
