<?php

namespace Bitrix\Crm\Integration;

use Bitrix\Crm\Integration\DocumentGenerator\CustomField\FieldController;
use Bitrix\Crm\Integration\DocumentGenerator\CreationOperationContext;
use Bitrix\Crm\Integration\DocumentGenerator\DataProvider;
use Bitrix\Crm\Integration\DocumentGenerator\ProductLoader;
use Bitrix\Crm\Integration\DocumentGenerator\Template;
use Bitrix\Crm\Integration\Rest\EventManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Settings\InvoiceSettings;
use Bitrix\Crm\Timeline\DocumentController;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\DocumentGenerator\Body\PlainText;
use Bitrix\DocumentGenerator\CreationMethod;
use Bitrix\DocumentGenerator\DataProviderManager;
use Bitrix\DocumentGenerator\DataProvider\Filterable;
use Bitrix\DocumentGenerator\Document;
use Bitrix\DocumentGenerator\Driver;
use Bitrix\DocumentGenerator\Model\DocumentBindingTable;
use Bitrix\DocumentGenerator\Model\DocumentTable;
use Bitrix\DocumentGenerator\Model\TemplateProviderTable;
use Bitrix\DocumentGenerator\Model\TemplateTable;
use Bitrix\DocumentGenerator\Nameable;
use Bitrix\DocumentGenerator\VirtualDocument;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\Exception as DbException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Data\Storage\Exception\StorageException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Event;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Text\Encoding;
use Bitrix\Main\Web\Uri;
use Bitrix\Transformer\Integration\Baas;

class DocumentGeneratorManager
{
	public const PROVIDER_LIST_EVENT_NAME = 'onGetDataProviderList';
	public const DOCUMENT_CREATE_EVENT_NAME = 'onCreateDocument';
	public const DOCUMENT_UPDATE_EVENT_NAME = 'onUpdateDocument';
	public const DOCUMENT_PUBLIC_VIEW_EVENT_NAME = 'onPublicView';
	public const DOCUMENT_DELETE_EVENT_NAME = '\Bitrix\DocumentGenerator\Model\Document::OnBeforeDelete';

	public const VALUE_PAYMENT_ID = '_paymentId';

	public const PLACEHOLDER_STREAMING_METHODS = [
		'iterateDefaultTemplateFields',
		'resolveProviderPlaceholders',
		'getProviderNodeChildren',
	];

	protected $isEnabled;

	private ?bool $isPlaceholderStreamingAvailable = null;

	public function __construct()
	{
		$this->isEnabled = Loader::includeModule('documentgenerator');
	}

	/**
	 * @return DocumentGeneratorManager
	 */
	public static function getInstance(): DocumentGeneratorManager
	{
		return ServiceLocator::getInstance()->get('crm.integration.documentgeneratormanager');
	}

	public function getProductLoader(): ProductLoader
	{
		return ServiceLocator::getInstance()->get('crm.integration.documentgeneratormanager.productLoader');
	}

	/**
	 * Returns true if module documentgenerator is enabled.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool
	{
		return ($this->isEnabled && Driver::getInstance()->isEnabled());
	}

	/**
	 * Returns true if the placeholder selectors can read the fields of documentgenerator by slices:
	 * the installed documentgenerator has every method of PLACEHOLDER_STREAMING_METHODS.
	 *
	 * @return bool
	 */
	public function isPlaceholderStreamingAvailable(): bool
	{
		if ($this->isPlaceholderStreamingAvailable === null)
		{
			$isAvailable = (bool)$this->isEnabled;
			foreach (static::PLACEHOLDER_STREAMING_METHODS as $methodName)
			{
				$isAvailable = $isAvailable && $this->hasDataProviderManagerMethod($methodName);
			}

			$this->isPlaceholderStreamingAvailable = $isAvailable;
		}

		return $this->isPlaceholderStreamingAvailable;
	}

	protected function hasDataProviderManagerMethod(string $methodName): bool
	{
		return method_exists(DataProviderManager::class, $methodName);
	}

	/**
	 * Returns true if current user can access to some actions with documents.
	 *
	 * @return bool
	 */
	public function isDocumentButtonAvailable(): bool
	{
		return (
			$this->isEnabled() && (
				Driver::getInstance()->getUserPermissions()->canViewDocuments() ||
				Driver::getInstance()->getUserPermissions()->canModifyTemplates()
			)
		);
	}

	/**
	 * Whether the "Documents" button is shown on the record: not for a reader the documents of the record are closed
	 * to ({@see DataProvider\CrmEntityDataProvider::isDocumentClosedTo()}) - he neither opens nor makes them.
	 *
	 * @param string|null $className - FQN of a provider
	 * @param mixed $value
	 */
	public function isDocumentButtonAvailableFor($className, $value): bool
	{
		if (!$this->isDocumentButtonAvailable())
		{
			return false;
		}

		$userId = (int)Container::getInstance()->getContext()->getUserId();
		if (
			!is_string($className)
			|| !is_scalar($value)
			|| (int)$value <= 0
			|| !is_a($className, DataProvider\CrmEntityDataProvider::class, true)
			|| !(new LegacyHistoryGuard())->mayCloseAnythingTo($userId)
		)
		{
			return true;
		}

		$provider = \Bitrix\DocumentGenerator\DataProviderManager::getInstance()->getDataProvider($className, $value);

		return !($provider instanceof DataProvider\CrmEntityDataProvider && $provider->isDocumentClosedTo($userId));
	}

	/**
	 * Returns parameters for "Documents" button.
	 *
	 * @param string $className - FQN of a provider
	 * @param mixed $value
	 * @return array
	 */
	public function getDocumentButtonParameters($className, $value): array
	{
		if(!$this->isDocumentButtonAvailableFor($className, $value))
		{
			return [];
		}
		// subscribe to changes in the list
		TemplateTable::getPullTag();
		\CJSCore::init(["documentpreview"]);
		Loc::loadMessages(__FILE__);
		$params = [
			'provider' => $className,
			'moduleId' => 'crm',
			'value' => $value,
			'sliderWidth' => 1060,
			'templateListUrl' => $this->getAddTemplateUrl($className),
			'className' => 'crm-btn-dropdown-document',
			'menuClassName' => 'document-toolbar-menu',
			'templatesText' => Loc::getMessage('CRM_DOCUMENTGENERATOR_ADD_NEW_TEMPLATE'),
			'documentsText' => Loc::getMessage('CRM_DOCUMENTGENERATOR_DOCUMENTS_LIST'),
		];
		$componentPath = \CComponentEngine::makeComponentPath('bitrix:crm.document.view');
		if(!empty($componentPath))
		{
			$params['loaderPath'] = getLocalPath('components'.$componentPath.'/templates/.default/images/document_view.svg');
			$documentUrl = new Uri(getLocalPath('components'.$componentPath.'/slider.php'));
			$documentUrl->addParams(['providerClassName' => $className,]);
			$params['documentUrl'] = $documentUrl->getUri();
		}

		return $params;
	}

	public function getDocumentDetailUrl(
		int $entityTypeId,
		?int $entityId = null,
		?int $documentId = null,
		?int $templateId = null
	): ?Uri
	{
		$provider = $this->getCrmOwnerTypeProvider($entityTypeId);
		if (!$provider)
		{
			return null;
		}
		$componentPath = \CComponentEngine::makeComponentPath('bitrix:crm.document.view');
		if (empty($componentPath))
		{
			return null;
		}

		$documentUrl = new Uri(getLocalPath('components'.$componentPath.'/slider.php'));
		$params = [
			'providerClassName' => $provider,
		];
		if ($entityId > 0)
		{
			$params['value'] = $entityId;
		}
		if ($documentId > 0)
		{
			$params['documentId'] = $documentId;
		}
		if ($templateId > 0)
		{
			$params['templateId'] = $templateId;
		}

		return $documentUrl->addParams($params);
	}

	/**
	 * Returns url to add template.
	 *
	 * @param string $provider
	 * @return bool|string
	 */
	public function getAddTemplateUrl($provider = null)
	{
		if($this->isEnabled() && Directory::isDirectoryExists(\Bitrix\Main\Application::getInstance()->getContext()->getServer()->getDocumentRoot().'/crm/documents/'))
		{
			$path = '/crm/documents/templates/';
			$uri = new Uri($path);
			if($provider)
			{
				$uri->addParams(['entityTypeId' => $provider]);
			}
			return $uri->getLocator();
		}

		return false;
	}

	/**
	 * Returns list of providers and their descriptions (@see \Bitrix\DocumentGenerator\Registry\DataProvider::getList())
	 *
	 * @return array
	 */
	public static function getDataProviders(): array
	{
		static $result;
		if($result === null)
		{
			$result = [];
			if(static::getInstance()->isEnabled())
			{
				$providers = [
					DataProvider\Company::class,
					DataProvider\Contact::class,
					DataProvider\Deal::class,
					DataProvider\Lead::class,
					DataProvider\Quote::class,
					DataProvider\Order::class,
					DataProvider\Payment::class,
					DataProvider\Shipment::class,
					DataProvider\StoreDocumentArrival::class,
					DataProvider\StoreDocumentStoreAdjustment::class,
					DataProvider\StoreDocumentMoving::class,
					DataProvider\StoreDocumentDeduct::class,
					DataProvider\ShipmentDocumentRealization::class,
				];
				if (InvoiceSettings::getCurrent()->isOldInvoicesEnabled())
				{
					$providers[] = DataProvider\Invoice::class;
				}
				if (InvoiceSettings::getCurrent()->isSmartInvoiceEnabled())
				{
					$providers[] = DataProvider\SmartInvoice::class;
				}
				$providers = array_merge($providers, array_values(static::getDynamicProviders(true)));
				foreach($providers as $provider)
				{
					/** @var Nameable $provider */
					$className = mb_strtolower($provider);
					$result[$className] = [
						'NAME' => $provider::getLangName(),
						'CLASS' => $className,
						'MODULE' => 'crm',
					];
				}
			}
		}

		return $result;
	}

	public static function onModifyCustomFields(Event $event): void
	{
		if (!self::getInstance()->isEnabled())
		{
			return;
		}

		$templateId = (int)($event->getParameter('templateId') ?? 0);
		$values = $event->getParameter('customFields') ?? [];
		if ($templateId > 0 && is_array($values))
		{
			(new FieldController($templateId))->save($values);
		}
	}

	public static function onDeleteTemplate(Event $event): void
	{
		if (!self::getInstance()->isEnabled())
		{
			return;
		}

		$templateId = (int)($event->getParameter('templateId') ?? 0);
		if ($templateId > 0)
		{
			(new FieldController($templateId))->clear();
		}
	}

	/**
	 * @param Event $event
	 * @return bool
	 */
	public static function onCreateDocument(Event $event): bool
	{
		$document = $event->getParameter('document');
		/** @var Document $document */
		if($document)
		{
			$creationOperationContext = CreationOperationContext::getCurrent();
			$documentId = (int)$document->ID;
			if ($creationOperationContext !== null && $documentId > 0)
			{
				$creationOperationContext->rememberDocumentId($documentId);
				try
				{
					$creationOperationContext->persistDocumentId();
				}
				catch (StorageException | DbException)
				{
				}
			}

			$provider = $document->getProvider();
			if($provider && $provider instanceof DataProvider\CrmEntityDataProvider)
			{
				$provider->onDocumentCreate($document);

				$event = new Event('crm', EventManager::EVENT_DOCUMENTGENERATOR_DOCUMENT_ADD, [
					'document' => $document,
					'entityTypeId' => $provider->getCrmOwnerType(),
					'entityId' => (int)$provider->getSource(),
				]);
				$event->send();
			}
		}

		return true;
	}

	final public static function onDocumentTransformationComplete(Event $event): bool
	{
		try
		{
			$documentId = (int)$event->getParameter('documentId');
			if ($documentId <= 0 || !self::getInstance()->isEnabled())
			{
				return true;
			}

			$document = Document::loadById($documentId);
			if (!$document)
			{
				return true;
			}

			$provider = $document->getProvider();
			if (!$provider instanceof DataProvider\CrmEntityDataProvider)
			{
				return true;
			}

			$owner = $provider->getTimelineItemIdentifier();
			if (!$owner)
			{
				return true;
			}

			DocumentController::getInstance()->onDocumentTransformationComplete(
				$documentId,
				[
					'ENTITY_TYPE_ID' => $owner->getEntityTypeId(),
					'ENTITY_ID' => $owner->getEntityId(),
				],
			);
		}
		catch (\Throwable $throwable)
		{
			\Bitrix\Main\Application::getInstance()->getExceptionHandler()->writeToLog($throwable);
		}

		return true;
	}

	/**
	 * @param Event $event
	 * @return bool
	 */
	public static function onDeleteDocument(Event $event): bool
	{
		$primary = $event->getParameter('primary');
		if(is_array($primary))
		{
			$primary = $primary['ID'] ?? 0;
		}
		$document = Document::loadById($primary);
		if($document)
		{
			$provider = $document->getProvider();
			if($provider && $provider instanceof DataProvider\CrmEntityDataProvider)
			{
				$provider->onDocumentDelete($document);

				$event = new Event('crm', EventManager::EVENT_DOCUMENTGENERATOR_DOCUMENT_DELETE, [
					'document' => $document,
					'entityTypeId' => $provider->getCrmOwnerType(),
					'entityId' => (int)$provider->getSource(),
				]);
				$event->send();
			}
		}

		return true;
	}

	/**
	 * @param Event $event
	 * @return bool
	 */
	public static function onUpdateDocument(Event $event): bool
	{
		$document = $event->getParameter('document');
		/** @var Document $document */
		if($document)
		{
			$provider = $document->getProvider();
			if($provider && $provider instanceof DataProvider\CrmEntityDataProvider)
			{
				$provider->onDocumentUpdate($document);

				$event = new Event('crm', EventManager::EVENT_DOCUMENTGENERATOR_DOCUMENT_UPDATE, [
					'document' => $document,
					'entityTypeId' => $provider->getCrmOwnerType(),
					'entityId' => (int)$provider->getSource(),
				]);
				$event->send();
			}
		}

		return true;
	}

	/**
	 * @param Event $event
	 * @return bool
	 */
	public static function onPublicView(Event $event): bool
	{
		$document = $event->getParameter('document');
		$isFirstTime = ($event->getParameter('isFirstTime') === true);
		/** @var Document $document */
		if($document)
		{
			$provider = $document->getProvider();
			if($provider && $provider instanceof DataProvider\CrmEntityDataProvider)
			{
				$provider->onPublicView($document, $isFirstTime);
			}
		}

		return true;
	}

	public function getCrmOwnerTypeProvider(int $entityTypeId, bool $isSourceEntitiesOnly = true): ?string
	{
		$map = $this->getCrmOwnerTypeProvidersMap($isSourceEntitiesOnly);

		return ($map[$entityTypeId] ?? null);
	}

	/**
	 * Returns array where key - id from \CCrmOwnerType and value - data provider class name
	 *
	 * @param bool $isSourceEntitiesOnly. If true - returns only those providers which can be source for a new document.
	 * @return array
	 */
	public function getCrmOwnerTypeProvidersMap(bool $isSourceEntitiesOnly = true): array
	{
		$map = [
			\CCrmOwnerType::Lead => DataProvider\Lead::class,
			\CCrmOwnerType::Deal => DataProvider\Deal::class,
			\CCrmOwnerType::Contact => DataProvider\Contact::class,
			\CCrmOwnerType::Company => DataProvider\Company::class,
			\CCrmOwnerType::Invoice => DataProvider\Invoice::class,
			\CCrmOwnerType::Quote => DataProvider\Quote::class,
			\CCrmOwnerType::Order => DataProvider\Order::class,
			\CCrmOwnerType::OrderPayment => DataProvider\Payment::class,
			\CCrmOwnerType::OrderShipment => DataProvider\Shipment::class,

			\CCrmOwnerType::SuspendedLead => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedDeal => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedContact => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedCompany => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedQuote => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedInvoice => DataProvider\Suspended::class,
			\CCrmOwnerType::SuspendedOrder => DataProvider\Suspended::class,
		];

		foreach (static::getDynamicProviders($isSourceEntitiesOnly) as $entityTypeId => $provider)
		{
			$map[$entityTypeId] = $provider;
			$map[\CCrmOwnerType::getSuspendedDynamicTypeId($entityTypeId)] = DataProvider\Suspended::class;
		}

		if (InvoiceSettings::getCurrent()->isSmartInvoiceEnabled())
		{
			$map[\CCrmOwnerType::SmartInvoice] = DataProvider\SmartInvoice::class;
			$map[\CCrmOwnerType::SuspendedSmartInvoice] = DataProvider\Suspended::class;
		}

		return $map;
	}

	protected static function getDynamicProviders(bool $isSourceEntitiesOnly): array
	{
		$providers = [];

		$typesMap = Container::getInstance()->getDynamicTypesMap()->load([
			'isLoadCategories' => false,
			'isLoadStages' => false,
		]);
		foreach ($typesMap->getTypes() as $type)
		{
			if (
				!$isSourceEntitiesOnly
				|| (
					$isSourceEntitiesOnly
					&& $type->getIsDocumentsEnabled()
				)
			)
			{
				$entityTypeId = $type->getEntityTypeId();
				$providers[$entityTypeId] = DataProvider\Dynamic::getProviderCode($entityTypeId);
			}
		}

		return $providers;
	}

	/**
	 * @param $oldEntityTypeID
	 * @param $oldEntityID
	 * @param $newEntityTypeID
	 * @param $newEntityID
	 */
	public function transferDocumentsOwnership($oldEntityTypeID, $oldEntityID, $newEntityTypeID, $newEntityID): void
	{
		if(!$this->isEnabled)
		{
			return;
		}

		$providersMap = $this->getCrmOwnerTypeProvidersMap();
		$oldProvider = $providersMap[$oldEntityTypeID];
		$newProvider = $providersMap[$newEntityTypeID];
		if($oldProvider && $newProvider)
		{
			DocumentTable::transferOwnership($oldProvider, $oldEntityID, $newProvider, $newEntityID);
		}
	}

	/**
	 * @param $entityTypeId
	 * @param $entityId
	 * @return \Bitrix\Main\Result|null
	 */
	public function deleteDocumentsByOwner($entityTypeId, $entityId): ?Result
	{
		if(!$this->isEnabled)
		{
			return null;
		}

		$entityId = (int) $entityId;
		$provider = $this->getCrmOwnerTypeProvider($entityTypeId);
		if($provider && $entityId > 0)
		{
			return DocumentTable::deleteList([
				'=PROVIDER' => mb_strtolower($provider),
				'VALUE' => $entityId
			]);
		}

		return null;
	}

	public function getEntityTypeIdByProvider(string $provider): int
	{
		$providersMap = $this->getCrmOwnerTypeProvidersMap();

		$entityTypeId = array_search($provider, $providersMap, true);

		if (!is_int($entityTypeId))
		{
			$entityTypeId = \CCrmOwnerType::Undefined;
		}

		return $entityTypeId;
	}

	public function isEntitySupportsPaymentDocumentBinding(int $entityTypeId): bool
	{
		return $entityTypeId === \CCrmOwnerType::SmartInvoice;
	}

	public function getPaymentBoundDocumentId(int $paymentId): ?int
	{
		$binding = DocumentBindingTable::getList([
			'select' => ['DOCUMENT_ID'],
			'filter' => [
				'=ENTITY_NAME' => \CCrmOwnerType::OrderPaymentName,
				'=ENTITY_ID' => $paymentId,
			],
			'limit' => 1,
		])->fetchObject();

		return $binding ? $binding->get('DOCUMENT_ID') : null;
	}

	/**
	 * @param ItemIdentifier $item
	 * @return DocumentGenerator\Document[]
	 */
	public function getDocumentsByIdentifier(ItemIdentifier $item, int $paymentId = null): array
	{
		$result = [];

		$provider = $this->getCrmOwnerTypeProvider($item->getEntityTypeId());
		if (!$provider)
		{
			return $result;
		}

		$documents = DocumentTable::getList([
			'select' => ['ID', 'TITLE', 'VALUES'],
			'order' => [
				'UPDATE_TIME' => 'DESC',
			],
			'filter' => [
				'=PROVIDER' => mb_strtolower($provider),
				'VALUE' => $item->getEntityId(),
			],
		]);
		while ($document = $documents->fetch())
		{
			$values = $document['VALUES'];
			if ($paymentId > 0)
			{
				if (!isset($values[static::VALUE_PAYMENT_ID]) || (int)$values[static::VALUE_PAYMENT_ID] !== $paymentId)
				{
					continue;
				}
			}
			$withStamps = $values[\Bitrix\DocumentGenerator\Document::STAMPS_ENABLED_PLACEHOLDER] ?? false;
			$result[] =
				(new DocumentGenerator\Document)
					->setId($document['ID'])
					->setTitle($document['TITLE'])
					->setDetailUrl($this->getDocumentDetailUrl(
						$item->getEntityTypeId(),
						$item->getEntityId(),
						$document['ID']
					))
					->setIsWithStamps($withStamps)
			;
		}

		return $result;
	}

	public function getTemplatesByEntityTypeId(int $entityTypeId, int $userId = null): array
	{
		$result = [];

		$provider = $this->getCrmOwnerTypeProvider($entityTypeId);

		if (!$provider)
		{
			return $result;
		}

		$templates = TemplateTable::getListByClassName(mb_strtolower($provider), $userId);
		foreach ($templates as $template)
		{
			$result[] = (new Template())
				->setId($template['ID'])
				->setTitle($template['NAME'])
				->setIsWithStamps($template['WITH_STAMPS'] === 'Y')
			;
		}

		return $result;
	}

	/**
	 * @param ItemIdentifier $item
	 * @return Template[]
	 */
	public function getTemplatesByIdentifier(ItemIdentifier $item, int $userId = null): array
	{
		$result = [];

		$provider = $this->getCrmOwnerTypeProvider($item->getEntityTypeId());
		if (!$provider)
		{
			return $result;
		}

		$templates = TemplateTable::getListByClassName(
			mb_strtolower($provider),
			$userId,
			$item->getEntityId(),
		);
		foreach ($templates as $template)
		{
			$result[] =
				(new Template())
					->setId($template['ID'])
					->setTitle($template['NAME'])
					->setDocumentCreationUrl($this->getDocumentDetailUrl(
						$item->getEntityTypeId(),
						$item->getEntityId(),
						null,
						$template['ID'],
					))
					->setIsWithStamps($template['WITH_STAMPS'] === 'Y')
			;
		}

		return $result;
	}

	public function bindDocumentToPayment(int $documentId, int $paymentId): Result
	{
		if (!$this->isEnabled())
		{
			return (new Result())->addError(new Error('Document Generator is not available'));
		}

		DocumentBindingTable::deleteBindings(\CCrmOwnerType::OrderPaymentName, $paymentId);

		return DocumentBindingTable::bindDocument(
			$documentId,
			\CCrmOwnerType::OrderPaymentName,
			$paymentId
		);
	}

	public function clearPaymentBindings(int $paymentId): void
	{
		if ($this->isEnabled())
		{
			DocumentBindingTable::deleteBindings(\CCrmOwnerType::OrderPaymentName, $paymentId);
		}
	}

	public function getLastBoundPaymentDocumentTemplateId(): ?int
	{
		$lastBinding = DocumentBindingTable::getList([
			'select' => ['DOCUMENT.TEMPLATE_ID'],
			'order' => ['ID' => 'DESC'],
			'filter' => [
				'=ENTITY_NAME' => \CCrmOwnerType::OrderPaymentName,
			],
			'limit' => 1,
		])->fetch();

		return $lastBinding['DOCUMENT.TEMPLATE_ID'] ?? null;
	}

	public function createDocumentForItem(ItemIdentifier $identifier, int $templateId, int $paymentId = null): Result
	{
		$result = new Result();

		$provider = $this->getCrmOwnerTypeProvider($identifier->getEntityTypeId());
		if (!$provider)
		{
			return $result->addError(new Error('Provider for entityTypeId ' . $identifier->getEntityTypeId() . ' is not found'));
		}
		$template = \Bitrix\DocumentGenerator\Template::loadById($templateId);
		if (!$template)
		{
			return $result->addError(new Error('Template ' . $templateId . ' not found'));
		}
		$template->setSourceType($provider);
		$document = \Bitrix\DocumentGenerator\Document::createByTemplate($template, $identifier->getEntityId());
		if (!$document)
		{
			return $result->addError(new Error('Could not create document'));
		}

		CreationMethod::markDocumentAsCreatedByPublic($document);

		if ($paymentId > 0)
		{
			$document->setValues([
				static::VALUE_PAYMENT_ID => $paymentId,
			]);
		}

		return $document->getFile(true, true);
	}

	public function copyTemplatesProviders(string $sourceProvider, string $destinationProvider): Result
	{
		$result = new Result();

		$templates = TemplateTable::getListByClassName($sourceProvider);
		foreach ($templates as $template)
		{
			$bindResult = $this->bindProviderToTemplate($destinationProvider, $template['ID']);
			if (!$bindResult->isSuccess())
			{
				$result->addErrors($bindResult->getErrors());
			}
		}

		return $result;
	}

	final public function bindToAssociatedInstalledDefaultTemplates(string $provider): Result
	{
		if (!$this->isEnabled())
		{
			return new Result();
		}

		$result = new Result();
		foreach ($this->getAssociatedInstalledDefaultTemplatesIds($provider) as $templateId)
		{
			$bindResult = $this->bindProviderToTemplate($provider, $templateId);
			if (!$bindResult->isSuccess())
			{
				$result->addErrors($bindResult->getErrors());
			}
		}

		return $result;
	}

	private function getAssociatedInstalledDefaultTemplatesIds(string $provider): array
	{
		if (!$this->isEnabled())
		{
			return [];
		}

		$result = \Bitrix\DocumentGenerator\Controller\Template::getDefaultTemplateList(['MODULE_ID' => 'crm']);

		if (!$result->isSuccess())
		{
			return [];
		}

		$installed = [];
		foreach ($result->getData() as $template)
		{
			$isExists = isset($template['ID']) && $template['ID'] > 0;
			$isWasDeleted = isset($template['IS_DELETED']) && $template['IS_DELETED'] === 'Y';
			if ($isExists && !$isWasDeleted && $this->isProviderInList($provider, $template['PROVIDERS'] ?? []))
			{
				$installed[] = (int)$template['ID'];
			}
		}

		return $installed;
	}

	/**
	 * Check if provider is in list by whatever alias (provider_1, provider_category_1).
	 * We don't call @see Filterable::getExtendedList() here because callsite includes module installation, and DB/runtime state is likely incorrect.
	 */
	private function isProviderInList(string $provider, array $providersList): bool
	{
		$needleAliases = $this->makeProviderAliases($provider);
		$haystackAliases = [];
		foreach ($providersList as $haystackProvider)
		{
			$haystackAliases = [...$haystackAliases, ...$this->makeProviderAliases($haystackProvider)];
		}

		return !empty(array_intersect($haystackAliases, $needleAliases));
	}

	private function makeProviderAliases(string $provider): array
	{
		$aliases = [mb_strtolower($provider)];

		$exploded = explode('_', $provider);
		if (count($exploded) > 1)
		{
			$aliases[] = mb_strtolower($exploded[0]);
		}

		return $aliases;
	}

	private function bindProviderToTemplate(string $provider, int $templateId): Result
	{
		try
		{
			return TemplateProviderTable::add([
				'TEMPLATE_ID' => $templateId,
				'PROVIDER' => $provider,
			]);
		}
		catch (DuplicateEntryException)
		{
			// well, it means already bound
			return new Result();
		}
		catch (SqlQueryException $exception)
		{
			return (new Result())->addError(Error::createFromThrowable($exception));
		}
	}

	public function replacePlaceholdersInText(
		int $entityTypeId,
		int $entityId,
		string $text,
		?string $placeholderForEmptyValue = null,
		bool $isCheckFields = true
	): ?string
	{
		if (!static::getInstance()->isEnabled())
		{
			return null;
		}

		if (
			$entityId <= 0
			|| empty($text)
			|| !\CCrmOwnerType::isCorrectEntityTypeId($entityTypeId)
		)
		{
			return null;
		}

		$text = (string)Encoding::convertToUtf($text);

		$template = \Bitrix\DocumentGenerator\Template::loadFromArray([
			'BODY_TYPE' => PlainText::class,
			'BODY_CONTENT' => $text
		]);

		$providerClassName = $this->getCrmOwnerTypeProvider($entityTypeId, false);
		if (!$providerClassName)
		{
			return null;
		}

		$template->setSourceType($providerClassName);

		$document = VirtualDocument::createByTemplate($template, $entityId);
		if ($document)
		{
			Driver::getInstance()->getDefaultNumerator(); // previously setup default numerator

			if ($placeholderForEmptyValue !== null)
			{
				$document->setPlaceholderForFieldEmptyValue($placeholderForEmptyValue);
			}

			$result = DataProvider\CrmEntityDataProvider::whileFillingText(
				static fn () => $document
					->setCheckFields($isCheckFields)
					->setIsCheckAccess(true)
					->getProcessedResult()
			);
			if ($result->isSuccess())
			{
				$content = $result->getData()['BODY']->getContent();

				return Encoding::convertEncodingToCurrent($content);
			}
		}

		return null;
	}

	/**
	 * Fills the placeholders of an existing record of CRM in a text on behalf of the system, as a robot of CRM fills
	 * its message: the text is the same whoever the user of the hit is.
	 *
	 * The contract:
	 * - no access to the document or to the records is checked;
	 * - nothing is cut for a reader or for an author, also inside
	 *   {@see DataProvider\CrmEntityDataProvider::forReader()}/{@see DataProvider\CrmEntityDataProvider::forSender()};
	 * - every field is seen, the user fields hidden by their visibility included, whoever the user of the hit is;
	 * - the aliases of the fields (`COPY`) are always filled.
	 *
	 * The way the module of the documents fills a text, as it is:
	 * - an empty text is an empty string;
	 * - an unknown placeholder is an empty string (`documentgenerator/lib/body.php`, `Body::getReplaceValue()`);
	 * - $placeholderForEmptyValue replaces an empty value only when it is true as a boolean: '0' replaces nothing
	 *   (`documentgenerator/lib/document.php`, `Document::processInContext()`);
	 * - the values are formatted as by {@see self::replacePlaceholdersInText()}.
	 *
	 * @return string|null null when the generator of the documents is not available, the id is not positive, the
	 *     type is unknown or has no provider of the documents, or the document is not built
	 */
	public function replacePlaceholdersInTextAsService(
		int $entityTypeId,
		int $entityId,
		string $text,
		?string $placeholderForEmptyValue = null,
	): ?string
	{
		if (!$this->isEnabled() || $entityId <= 0 || !\CCrmOwnerType::isCorrectEntityTypeId($entityTypeId))
		{
			return null;
		}

		$providerClassName = $this->getCrmOwnerTypeProvider($entityTypeId, false);
		if (!$providerClassName)
		{
			return null;
		}

		if ($text === '')
		{
			return '';
		}

		$template = \Bitrix\DocumentGenerator\Template::loadFromArray([
			'BODY_TYPE' => PlainText::class,
			'BODY_CONTENT' => (string)Encoding::convertToUtf($text),
		]);
		$template->setSourceType($providerClassName);
		$body = $template->getBody();
		if (!$body)
		{
			return null;
		}

		$placeholders = $body->getPlaceholders();
		if (empty($placeholders))
		{
			return $text;
		}

		$document = VirtualDocument::createByTemplate($template, $entityId);
		if (!$document)
		{
			return null;
		}

		Driver::getInstance()->getDefaultNumerator(); // previously setup default numerator

		if ($placeholderForEmptyValue !== null)
		{
			$document->setPlaceholderForFieldEmptyValue($placeholderForEmptyValue);
		}

		// The placeholders are resolved by the providers of the service text, not by the ones the hit keeps: its
		// values mark a provider only while it is filled.
		$result = DataProvider\CrmEntityDataProvider::fillServiceText(
			static function (array $values) use ($document, $providerClassName, $placeholders) {
				$fields = DataProviderManager::getInstance()->getDefaultTemplateFields(
					$providerClassName,
					$placeholders,
					['VALUES' => $values],
					true,
					true,
				);
				$document->setValues($values)->setFields($fields);

				return DataProvider\CrmEntityDataProvider::whileFillingText(
					static fn () => $document->setIsCheckAccess(false)->getProcessedResult()
				);
			}
		);
		if (!$result->isSuccess())
		{
			return null;
		}

		return Encoding::convertEncodingToCurrent($result->getData()['BODY']->getContent());
	}

	/**
	 * @internal
	 */
	final public function isBaasFastTransformFeatureAvailable(): bool
	{
		return (bool)$this->getBaasFastTransformFeature()?->isAvailable();
	}

	/**
	 * @internal
	 */
	public function isBaasFastTransformFeatureActive(): bool
	{
		return (bool)$this->getBaasFastTransformFeature()?->isActive();
	}

	private function getBaasFastTransformFeature(): ?object
	{
		if (
			!Loader::includeModule('transformer')
			|| !is_callable('\Bitrix\Transformer\Integration\Baas::getDedicatedControllerFeature')
		)
		{
			return null;
		}

		return Baas::getDedicatedControllerFeature();
	}
}
