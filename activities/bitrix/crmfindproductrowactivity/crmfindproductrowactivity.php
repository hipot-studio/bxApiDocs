<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\Mixins\ChecksResolvedTargetAccessTrait;
use Bitrix\Bizproc\Activity\Mixins\EntityFilter;
use Bitrix\Bizproc\Activity\Mixins\TargetDocumentResolverTrait;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\Automation\Engine\ConditionGroup;
use Bitrix\Bizproc\FieldType;
use Bitrix\Catalog\StoreTable;
use Bitrix\Crm\Activity\Access\CatalogAccessChecker;
use Bitrix\Crm\ProductRowTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class CBPCrmFindProductRowActivity extends BaseActivity implements IBPConfigurableActivity
{
	use TargetDocumentResolverTrait;
	use EntityFilter;
	use ChecksResolvedTargetAccessTrait;

	private const PARAM_ROW_FILTER = 'RowFilter';
	private const RETURN_PRODUCT_ROW_ID = 'ProductRowId';

	private const FIELD_STORE_ID = 'STORE_ID';
	private const RESERVATION_STORE_ID = 'PRODUCT_ROW_RESERVATION.STORE_ID';
	private const FIELD_PRODUCT_NAME = 'PRODUCT_NAME';
	private const EFFECTIVE_PRODUCT_NAME = 'CP_PRODUCT_NAME';

	private const ERROR_DOCUMENT_NOT_DEAL = 'DOCUMENT_NOT_DEAL';
	private const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	private const ERROR_DEAL_NOT_FOUND = 'DEAL_NOT_FOUND';
	private const ERROR_FILTER_INVALID = 'FILTER_INVALID';

	protected static $requiredModules = ['crm'];

	private static ?array $storeOptions = null;

	public function __construct($name)
	{
		parent::__construct($name);

		$this->arProperties = [
			'Title' => '',
			self::PARAM_ROW_FILTER => ['items' => []],
			self::RETURN_PRODUCT_ROW_ID => null,
		];

		$this->setPropertiesTypes([
			self::RETURN_PRODUCT_ROW_ID => ['Type' => FieldType::INT],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	protected function internalExecute(): ErrorCollection
	{
		$this->setProperty(self::RETURN_PRODUCT_ROW_ID, null);

		$documentId = $this->resolveTargetDocumentId();
		$dealId = self::resolveDealId($documentId);
		if ($dealId <= 0)
		{
			return self::errorOf(self::ERROR_DOCUMENT_NOT_DEAL);
		}

		if (!$this->canReadResolvedTarget($documentId))
		{
			return new ErrorCollection([
				new Error($this->getResolvedTargetAccessDeniedMessage(), self::ERROR_ACCESS_DENIED),
			]);
		}

		if (!Container::getInstance()->getFactory(CCrmOwnerType::Deal)?->getItem($dealId, ['ID']))
		{
			return self::errorOf(self::ERROR_DEAL_NOT_FOUND);
		}

		$rowFilter = $this->buildRowFilter();
		if ($rowFilter === null)
		{
			return self::errorOf(self::ERROR_FILTER_INVALID);
		}

		$rowId = self::findRowId($dealId, self::mapRowConditions($rowFilter));
		if ($rowId === null)
		{
			if ($this->workflow->isDebug())
			{
				$this->log(Loc::getMessage('CRM_BP_FPR_NOT_FOUND') ?? '', 0, CBPTrackingType::Debug);
			}

			return new ErrorCollection();
		}

		if (method_exists($this, 'writeOutputProperty'))
		{
			$this->writeOutputProperty(self::RETURN_PRODUCT_ROW_ID, $rowId);
		}
		else
		{
			$this->setProperty(self::RETURN_PRODUCT_ROW_ID, $rowId);
		}

		return new ErrorCollection();
	}

	protected function reInitialize()
	{
		parent::reInitialize();
		$this->setProperty(self::RETURN_PRODUCT_ROW_ID, null);
	}

	private static function resolveDealId(array $documentId): int
	{
		if (
			($documentId[0] ?? null) !== 'crm'
			|| !isset($documentId[2])
			|| !is_scalar($documentId[2])
			|| !str_contains((string)$documentId[2], '_')
		)
		{
			return 0;
		}

		[$entityTypeId, $entityId] = CCrmBizProcHelper::resolveEntityId($documentId);

		return $entityTypeId === CCrmOwnerType::Deal ? max((int)$entityId, 0) : 0;
	}

	private static function findRowId(int $dealId, array $rowFilter): ?int
	{
		$filter = ['=OWNER_TYPE' => CCrmOwnerTypeAbbr::Deal, '=OWNER_ID' => $dealId];
		if ($rowFilter)
		{
			$filter[] = $rowFilter;
		}

		$row = ProductRowTable::getList([
			'select' => ['ID'],
			'filter' => $filter,
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		return $row ? (int)$row['ID'] : null;
	}

	private static function mapRowConditions(array $filter): array
	{
		$mapped = [];
		foreach ($filter as $key => $value)
		{
			if (is_string($key) && preg_match('/^(\W*)' . self::FIELD_STORE_ID . '$/', $key, $matches))
			{
				$mapped[] = self::buildStoreCondition($matches[1], $value);
			}
			elseif (is_string($key) && preg_match('/^(\W*)' . self::FIELD_PRODUCT_NAME . '$/', $key, $matches))
			{
				$mapped[] = self::buildNameCondition($matches[1], $value);
			}
			elseif (is_array($value) && !is_string($key))
			{
				$mapped[$key] = self::mapRowConditions($value);
			}
			else
			{
				$mapped[$key] = $value;
			}
		}

		return $mapped;
	}

	private static function buildStoreCondition(string $operator, mixed $value): array
	{
		$field = self::RESERVATION_STORE_ID;
		if (CBPHelper::isEmptyValue($value))
		{
			return match ($operator)
			{
				'=' => ['LOGIC' => 'OR', ['=' . $field => null], ['=' . $field => 0]],
				'!=' => ['>' . $field => 0],
				default => [$operator . $field => $value],
			};
		}

		$value = is_array($value) ? array_map('intval', $value) : (int)$value;

		return match ($operator)
		{
			'!=', '!@' => ['LOGIC' => 'OR', [$operator . $field => $value], ['=' . $field => null]],
			default => [$operator . $field => $value],
		};
	}

	private static function buildNameCondition(string $operator, mixed $value): array
	{
		$field = self::EFFECTIVE_PRODUCT_NAME;
		if (($operator === '!%' || $operator === '!@') && !CBPHelper::isEmptyValue($value))
		{
			return ['LOGIC' => 'OR', [$operator . $field => $value], ['=' . $field => '']];
		}

		return [$operator . $field => $value];
	}

	private static function errorOf(string $code): ErrorCollection
	{
		$message = match ($code)
		{
			self::ERROR_DOCUMENT_NOT_DEAL => Loc::getMessage('CRM_BP_FPR_ERROR_DOCUMENT_NOT_DEAL'),
			self::ERROR_DEAL_NOT_FOUND => Loc::getMessage('CRM_BP_FPR_ERROR_DEAL_NOT_FOUND'),
			self::ERROR_FILTER_INVALID => Loc::getMessage('CRM_BP_FPR_ERROR_FILTER_INVALID'),
		};

		return new ErrorCollection([new Error($message ?? '', $code)]);
	}

	private function buildRowFilter(): ?array
	{
		$value = $this->{self::PARAM_ROW_FILTER};
		if (CBPHelper::isEmptyValue($value))
		{
			return [];
		}
		if (!is_array($value))
		{
			return null;
		}

		$conditionGroup = new ConditionGroup($value);
		if (!$conditionGroup->getItems())
		{
			return [];
		}

		$filter = $this->getOrmFilter(
			$conditionGroup,
			self::getDealDocumentType(),
			self::getRowFilterFieldsMap(false),
		);

		return $this->isOrmFilterValid() && $this->isOrmFilterComplete() ? $filter : null;
	}

	public static function getPropertiesDialog(
		$documentType,
		$activityName,
		$workflowTemplate,
		$workflowParameters,
		$workflowVariables,
		$currentValues = null,
		$formName = '',
		$popupWindow = null,
		$siteId = ''
	)
	{
		$dialog = parent::getPropertiesDialog(
			$documentType,
			$activityName,
			$workflowTemplate,
			$workflowParameters,
			$workflowVariables,
			$currentValues,
			$formName,
			$popupWindow,
			$siteId,
		);

		if ($dialog instanceof PropertiesDialog && !CatalogAccessChecker::hasAccess())
		{
			$dialog->setRenderer(CatalogAccessChecker::getDialogRenderer());
		}

		return $dialog;
	}

	public static function getPropertiesDialogValues(
		$documentType,
		$activityName,
		&$workflowTemplate,
		&$workflowParameters,
		&$workflowVariables,
		$currentValues,
		&$errors
	): bool
	{
		if (!static::checkModules() || !CatalogAccessChecker::hasAccess())
		{
			return false;
		}

		return parent::getPropertiesDialogValues(
			$documentType,
			$activityName,
			$workflowTemplate,
			$workflowParameters,
			$workflowVariables,
			$currentValues,
			$errors,
		);
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		return self::buildPropertiesMap(true);
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return self::buildPropertiesMap($dialog !== null);
	}

	public static function getAiPassthroughSettingNames(array $documentType): array
	{
		return [self::PARAM_ROW_FILTER];
	}

	private static function buildPropertiesMap(bool $forDialog): array
	{
		if (!static::checkModules())
		{
			return [];
		}

		return [
			self::PARAM_ROW_FILTER => [
				'Name' => Loc::getMessage('CRM_BP_FPR_ROW_FILTER') ?? '',
				'ShowFieldLabel' => false,
				'FieldName' => 'row_filter',
				'Type' => FieldType::CONDITIONGROUP,
				'Required' => false,
				'Settings' => [
					'Fields' => array_values(self::getRowFilterFieldsMap($forDialog)),
					'documentType' => self::getDealDocumentType(),
					'Prefix' => 'row_filter_',
					'caption' => [
						'head' => Loc::getMessage('CRM_BP_FPR_ROW_FILTER') ?? '',
						'collapsed' => Loc::getMessage('CRM_BP_FPR_ROW_FILTER_COLLAPSED') ?? '',
					],
				],
			],
		];
	}

	private static function getRowFilterFieldsMap(bool $forDialog): array
	{
		$fields = [
			'PRODUCT_ID' => [FieldType::INT, 'CRM_BP_FPR_FIELD_PRODUCT_ID'],
			'PRODUCT_NAME' => [FieldType::STRING, 'CRM_BP_FPR_FIELD_PRODUCT_NAME'],
			'QUANTITY' => [FieldType::DOUBLE, 'CRM_BP_FPR_FIELD_QUANTITY'],
		];

		if (!$forDialog)
		{
			$fields[self::FIELD_STORE_ID] = [FieldType::INT, 'CRM_BP_FPR_FIELD_STORE_ID'];
		}
		elseif (Loader::includeModule('catalog'))
		{
			$fields[self::FIELD_STORE_ID] = [FieldType::SELECT, 'CRM_BP_FPR_FIELD_STORE_ID'];
		}

		$map = [];
		foreach ($fields as $id => [$type, $phrase])
		{
			$map[$id] = [
				'Id' => $id,
				'Name' => Loc::getMessage($phrase) ?? '',
				'Type' => $type,
				'Multiple' => false,
			];
		}

		if ($forDialog && isset($map[self::FIELD_STORE_ID]))
		{
			$map[self::FIELD_STORE_ID]['Options'] = self::getStoreOptions();
		}

		return $map;
	}

	private static function getStoreOptions(): array
	{
		if (!CatalogAccessChecker::hasAccess())
		{
			return [];
		}
		if (self::$storeOptions !== null)
		{
			return self::$storeOptions;
		}

		$options = [];
		$stores = StoreTable::getList([
			'select' => ['ID', 'TITLE'],
			'filter' => ['=ACTIVE' => 'Y'],
			'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
		]);
		while ($store = $stores->fetch())
		{
			$options[(int)$store['ID']] = (string)$store['TITLE'];
		}
		self::$storeOptions = $options;

		return $options;
	}

	private static function getDealDocumentType(): array
	{
		return CCrmBizProcHelper::ResolveDocumentType(CCrmOwnerType::Deal);
	}
}
