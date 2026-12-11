<?php

namespace Bitrix\Crm\Integration\DocumentGenerator\DataProvider;

\Bitrix\Main\Loader::includeModule('documentgenerator');

use Bitrix\Crm\Automation\Trigger\DocumentCreateTrigger;
use Bitrix\Crm\Automation\Trigger\DocumentViewTrigger;
use Bitrix\Crm\Binding\OrderEntityTable;
use Bitrix\Crm\CompanyTable;
use Bitrix\Crm\ContactTable;
use Bitrix\Crm\Conversion\Entity\EntityConversionMapTable;
use Bitrix\Crm\EntityBankDetail;
use Bitrix\Crm\EntityRequisite;
use Bitrix\Crm\Field;
use Bitrix\Crm\Format\PersonNameFormatter;
use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\Integration\DocumentGenerator\CustomField\Field\Extension\PaymentQrCodePurpose;
use Bitrix\Crm\Integration\DocumentGenerator\DateOnlyParser;
use Bitrix\Crm\Integration\DocumentGenerator\Value\Money;
use Bitrix\Crm\Integration\DocumentGeneratorManager;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Requisite\EntityLink;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Timeline\DocumentController;
use Bitrix\Crm\Timeline\DocumentEntry;
use Bitrix\Crm\Timeline\TimelineType;
use Bitrix\Crm\UI\Barcode;
use Bitrix\Crm\UI\Barcode\Payment\DataAssembler;
use Bitrix\Crm\UI\Barcode\Payment\TransactionData;
use Bitrix\Crm\V2\Internal\Service\SystemField\AvailabilityService;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\DocumentGenerator\CreationMethod;
use Bitrix\DocumentGenerator\DataProvider;
use Bitrix\DocumentGenerator\DataProvider\EntityDataProvider;
use Bitrix\DocumentGenerator\DataProvider\User;
use Bitrix\DocumentGenerator\DataProviderManager;
use Bitrix\DocumentGenerator\Document;
use Bitrix\DocumentGenerator\Integration\Numerator\DocumentNumerable;
use Bitrix\DocumentGenerator\Nameable;
use Bitrix\DocumentGenerator\Template;
use Bitrix\DocumentGenerator\Value\DateTime;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Numerator\Hashable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\Condition;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Filter\Expressions\ColumnExpression;
use Bitrix\Main\Type;

abstract class CrmEntityDataProvider extends EntityDataProvider implements Hashable, DocumentNumerable, Nameable
{
	public const QR_CODE_FIELD_NAME = 'PAYMENT_QR_CODE';

	protected $multiFields;
	protected $linkData;
	protected $requisiteIds;
	protected $requisites;
	protected $bankDetailIds;
	protected $bankDetail;
	protected $myCompanyRequisiteIds;
	protected $myCompanyRequisites;
	protected $myCompanyBankDetailIds;
	protected $myCompanyBankDetail;
	protected $paymentQrCodePath;
	protected $crmUserTypeManager;
	protected $userFieldDescriptions = [];

	/** The fields of a provider read from a field of the record that is named otherwise. */
	private const RECORD_FIELDS = [
		'MY_COMPANY' => ['MYCOMPANY_ID'],
	];

	/** The fields of a provider that tell the clients of the record, by the entity type of the client. */
	private const CLIENT_FIELDS = [
		'COMPANY_ID' => \CCrmOwnerType::Company,
		'COMPANY' => \CCrmOwnerType::Company,
		'COMPANIES' => \CCrmOwnerType::Company,
		'CONTACT_ID' => \CCrmOwnerType::Contact,
		'CONTACT' => \CCrmOwnerType::Contact,
		'CONTACTS' => \CCrmOwnerType::Contact,
	];

	/** The fields of a provider and the columns of a row that carry a multifield of the record itself. */
	private const COMMUNICATION_FIELD = '/^(?:(EMAIL|PHONE|WEB|IM)(?:_|$)|(?:IMOL|SKYPE|ICQ)$)/';

	/**
	 * The key of the values of the options that marks a provider of a text the service sends on its own
	 * ({@see self::fillServiceText()}). The module of the documents hands these values from a provider down to the
	 * providers it builds of its fields, and keeps a provider by its options: the providers of such a text are apart
	 * from the ones the hit keeps for its user. A request gives the values of a document too, so the mark is the key
	 * of the service texts ({@see self::$serviceTextKey}), and it marks a provider only while a service text is filled.
	 */
	private const SERVICE_TEXT_MARK = '~CRM_SERVICE_TEXT';

	/** The key of the service texts of the process: an object, which no request carries. */
	private static ?\stdClass $serviceTextKey = null;

	private static int $serviceTextsBeingFilled = 0;

	/** @var list<array{id: int, readerId: int, mayClose: ?bool, views: array}> the innermost last */
	private static array $readerScopes = [];
	private static int $lastReaderScopeId = 0;

	/** @var array{0: self, 1: int, 2: int}|null the provider, the reader and the scope of the view built now */
	private static ?array $readerViewBeingBuilt = null;

	/** @var array<string, list<string>> */
	private static array $recordFieldsOfReferences = [];

	/** @var array<string, self|null> */
	private static array $probesOfReaders = [];

	private static int $textsBeingFilled = 0;

	/**
	 * The scope of the user a document is formed for ({@see self::viewOfTheAuthor()}), bound to the context of the
	 * module of the documents it is formed in.
	 *
	 * @var array{context: object, id: int, readerId: int, mayClose: bool, views: array}|null
	 */
	private static ?array $authorScope = null;

	/** The page of the module of the documents that offers the fields of a provider to choose for a template. */
	private const PLACEHOLDERS_PAGE = '/components/bitrix/documentgenerator.placeholders/slider.php';

	/** @var array{0: \WeakReference, 1: bool}|null the request of the hit, and whether it is the page above */
	private static ?array $placeholdersPageAnswer = null;

	/** @var array<string, bool> "the entity type|the record|the reader|the generation of the settings" */
	private static array $recordsClosedToReaders = [];

	/** @var array<string, bool> "the reader|the generation of the settings" */
	private array $documentClosedToReaders = [];

	/**
	 * The guard every provider asks, so that the pipelines of the records of a page are read once. It lives for a page
	 * ({@see self::readPipelinesOfSources()}) and for a bounded number of records: a long process (an agent, a queue)
	 * does not keep a pipeline a record has left.
	 */
	private static ?LegacyHistoryGuard $guardOfTheHit = null;

	private static ?int $generationOfTheGuard = null;

	private const RECORDS_A_GUARD_KEEPS = 500;

	private static int $recordsTheGuardKeeps = 0;

	/** @var array<string, true> "the entity type|the record" whose pipelines the page of the guard read at once */
	private static array $recordsOfThePage = [];

	/** @var array<string, bool> "the provider|the reader|the generation": whether its view may close anything */
	private static array $viewsThatMayClose = [];

	/** The row of the record as the provider read it, before any cut: its views are cut from it and read nothing. */
	private ?array $rowAsFetched = null;

	/** @var array<string, int|null> the provider (in the lower case) => the type of the record it names by its value */
	private static array $ownRecordTypes = [];

	/** @var array<int, ItemIdentifier|null> the record of the clients of the document, by the generation */
	private array $recordsOfClients = [];

	/** @var array<string, bool> on a probe of a reader: whether a field of the provider is closed to him */
	private array $closedNameAnswers = [];

	/** Set on the view of a reader: the copy of a provider the values of one reader are taken from. */
	private ?int $readerId = null;
	private int $readerScopeId = 0;
	private ?CrmEntityDataProvider $readerViewOf = null;
	private array $closedRowKeys = [];
	private array $closedClientTypeIds = [];
	private array $closedCommunicationTypes = [];

	abstract public function getCrmOwnerType();

	/**
	 * Builds a text that comes back to the one who asked for it (the preview of a message): what is closed to
	 * him in a record is not substituted. A text built outside is printed, or sent with no user, and is whole.
	 */
	public static function forReader(int $readerId, \Closure $build)
	{
		self::$readerScopes[] = [
			'id' => ++self::$lastReaderScopeId,
			'readerId' => $readerId,
			'mayClose' => null,
			'views' => [],
		];
		try
		{
			return $build();
		}
		finally
		{
			array_pop(self::$readerScopes);
		}
	}

	/**
	 * Builds a text a user sends from a record: what is closed to him is not substituted, the text is the one
	 * of his preview. A text sent with no user (a robot, a trigger) is built whole.
	 */
	public static function forSender(int $senderId, \Closure $build)
	{
		return $senderId > 0 ? self::forReader($senderId, $build) : $build();
	}

	/**
	 * Fills a text the service sends on its own: $fill builds the document of the text with the values it is given,
	 * the ones of the options of its root provider, and only the providers built with them give the text whole. Such
	 * a text has no reader: nothing is cut for anybody, and the user fields are not filtered by their visibility for
	 * the user of the hit.
	 *
	 * @internal Only for {@see DocumentGeneratorManager::replacePlaceholdersInTextAsService()}: not a contract for
	 *     other modules.
	 * @param \Closure(array): mixed $fill
	 */
	final public static function fillServiceText(\Closure $fill): mixed
	{
		$values = [self::SERVICE_TEXT_MARK => self::serviceTextKey()];
		self::$serviceTextsBeingFilled++;
		try
		{
			return $fill($values);
		}
		finally
		{
			self::$serviceTextsBeingFilled--;
		}
	}

	private static function serviceTextKey(): \stdClass
	{
		return self::$serviceTextKey ??= new \stdClass();
	}

	/**
	 * The only way the engine takes a value of a provider. For a reader the value comes from the view of the
	 * provider built for him: the provider itself is kept by the manager for the whole hit and stays whole.
	 */
	public function getValue($name)
	{
		if ($this->readerId !== null)
		{
			if (!self::isReaderScopeAlive($this->readerScopeId))
			{
				return $this->readerViewOf->getValue($name);
			}

			return $this->isClosedToReader((string)$name) ? '' : parent::getValue($name);
		}

		$view = $this->viewOfReader();

		return $view === null ? parent::getValue($name) : $view->getValue($name);
	}

	/** Whether the provider is of the service text being filled: a mark a request gives is no key and marks nothing. */
	private function isOfServiceText(): bool
	{
		if (self::$serviceTextsBeingFilled === 0 || self::$serviceTextKey === null)
		{
			return false;
		}

		return ($this->options['VALUES'][self::SERVICE_TEXT_MARK] ?? null) === self::$serviceTextKey;
	}

	private static function isReaderScopeAlive(int $scopeId): bool
	{
		foreach (self::$readerScopes as $scope)
		{
			if ($scope['id'] === $scopeId)
			{
				return true;
			}
		}

		return self::$authorScope !== null
			&& self::$authorScope['id'] === $scopeId
			&& self::$authorScope['context'] === DataProviderManager::getInstance()->getContext()
		;
	}

	/**
	 * Null outside a text built for a reader and for a reader nothing may be closed to: an administrator and a
	 * portal without settings get the value of before and pay nothing for it. A text the service sends has no
	 * reader, even inside a text built for one.
	 */
	private function viewOfReader(): ?self
	{
		if (self::$readerViewBeingBuilt !== null || $this->isOfServiceText())
		{
			return null;
		}
		if (self::$readerScopes === [])
		{
			return $this->viewOfTheAuthor();
		}

		$index = count(self::$readerScopes) - 1;
		$readerId = self::$readerScopes[$index]['readerId'];
		self::$readerScopes[$index]['mayClose'] ??= (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId);
		if (!self::$readerScopes[$index]['mayClose'])
		{
			return null;
		}

		$key = spl_object_id($this);
		if (!isset(self::$readerScopes[$index]['views'][$key]))
		{
			$view = $this->mayItsViewClose($readerId)
				? $this->buildViewOfReader($readerId, self::$readerScopes[$index]['id'])
				: null
			;
			self::$readerScopes[$index]['views'][$key] = [$this, $view];
		}

		return self::$readerScopes[$index]['views'][$key][1];
	}

	/**
	 * The view for the user a document is formed for. A document a user makes, updates or asks the fields of is
	 * formed in a context of the module of the documents that carries him and the check of his access: what is closed
	 * to him is not substituted, even where the template names it. A document formed with no check of the access (a
	 * robot, the payment of a client) or with no user, a text filled from a record (it is cut by itself) and a stored
	 * document are as before. Nothing more is asked for a user nothing may be closed to.
	 */
	private function viewOfTheAuthor(): ?self
	{
		if (self::$textsBeingFilled > 0)
		{
			return null;
		}

		$context = DataProviderManager::getInstance()->getContext();
		$readerId = $context->getIsCheckAccess() ? $context->getUserId() : 0;
		if ($readerId <= 0)
		{
			return null;
		}

		if (self::$authorScope === null || self::$authorScope['context'] !== $context)
		{
			self::$authorScope = [
				'context' => $context,
				'id' => ++self::$lastReaderScopeId,
				'readerId' => $readerId,
				'mayClose' => (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId),
				'views' => [],
			];
		}
		if (!self::$authorScope['mayClose'])
		{
			return null;
		}

		$key = spl_object_id($this);
		if (!isset(self::$authorScope['views'][$key]))
		{
			$view = $this->mayItsViewClose($readerId)
				? $this->buildViewOfReader($readerId, self::$authorScope['id'])
				: null
			;
			self::$authorScope['views'][$key] = [$this, $view];
		}

		return self::$authorScope['views'][$key][1];
	}

	/**
	 * Whether the view of the provider may cut anything for the reader in some pipeline: a field of the record, a
	 * client, a multifield of the record or of its client ({@see self::loadMultiFields()}). A provider of a type with
	 * nothing closed gives its values itself and builds no view.
	 */
	private function mayItsViewClose(int $readerId): bool
	{
		$key = implode('|', [static::class, $readerId, AvailabilityService::memoryGeneration()]);
		if (!isset(self::$viewsThatMayClose[$key]))
		{
			$entityTypeId = (int)$this->getCrmOwnerType();
			$concealment = new LegacyRowConcealment();
			$mayClose = $concealment->closedRowKeys($entityTypeId, null, $readerId) !== []
				|| self::guardOfTheHit()->mayCloseAnything([$entityTypeId], $readerId)
			;
			foreach (array_unique([$entityTypeId, \CCrmOwnerType::Contact, \CCrmOwnerType::Company]) as $holderTypeId)
			{
				$mayClose = $mayClose || $concealment->closedMultifieldTypeIds($holderTypeId, null, $readerId) !== [];
			}
			self::$viewsThatMayClose[$key] = $mayClose;
		}

		return self::$viewsThatMayClose[$key];
	}

	/**
	 * The fields of the provider as the page of the placeholders offers them to choose for a template: without the
	 * fields closed to its user in some pipeline of the type, as there is no record to tell the pipeline. Anywhere
	 * else, and to a user nothing may be closed to, the fields are whole: a document is formed by the whole list,
	 * and its values are cut for its user by themselves ({@see self::viewOfTheAuthor()}). A provider of a text the
	 * service sends gives its fields whole ({@see self::fieldsOfServiceText()}).
	 *
	 * @param array<string, array> $fields
	 * @return array<string, array>
	 */
	final protected function fieldsOfReader(array $fields): array
	{
		if ($this->isOfServiceText())
		{
			return self::fieldsOfServiceText($fields);
		}

		if ($fields === [] || !self::isPageOfPlaceholders())
		{
			return $fields;
		}

		$readerId = (int)\CCrmSecurityHelper::GetCurrentUserID();
		$probe = $readerId > 0 ? static::probeOfReader($readerId, null) : null;
		if ($probe === null)
		{
			return $fields;
		}

		foreach (array_keys($fields) as $name)
		{
			$probe->closedNameAnswers[$name] ??= $probe->isClosedToReader((string)$name);
			if ($probe->closedNameAnswers[$name])
			{
				unset($fields[$name]);
			}
		}

		return $fields;
	}

	/**
	 * The fields of a provider of a text the service sends: the providers they lead to are of that text too, also
	 * where the module of the documents hands no values down - the placeholders of a text are resolved, the items of
	 * a list are built.
	 *
	 * @param array<string, array> $fields
	 * @return array<string, array>
	 */
	private static function fieldsOfServiceText(array $fields): array
	{
		foreach ($fields as $name => $field)
		{
			if (!is_array($field) || empty($field['PROVIDER']))
			{
				continue;
			}

			$fields[$name]['OPTIONS']['VALUES'][self::SERVICE_TEXT_MARK] = self::serviceTextKey();
			if (isset($field['OPTIONS']['ITEM_PROVIDER']))
			{
				$fields[$name]['OPTIONS']['ITEM_OPTIONS']['VALUES'][self::SERVICE_TEXT_MARK] = self::serviceTextKey();
			}
		}

		return $fields;
	}

	private static function isPageOfPlaceholders(): bool
	{
		$request = \Bitrix\Main\Application::getInstance()->getContext()?->getRequest();
		if ($request === null)
		{
			return false;
		}

		if (self::$placeholdersPageAnswer === null || self::$placeholdersPageAnswer[0]->get() !== $request)
		{
			// The script that runs, not the address asked: the page is a file of its own.
			$page = mb_strtolower(str_replace('\\', '/', (string)$request->getScriptName()));
			self::$placeholdersPageAnswer = [
				\WeakReference::create($request),
				str_ends_with($page, self::PLACEHOLDERS_PAGE),
			];
		}

		return self::$placeholdersPageAnswer[1];
	}

	private function buildViewOfReader(int $readerId, int $scopeId): self
	{
		self::$readerViewBeingBuilt = [$this, $readerId, $scopeId];
		try
		{
			$view = new static($this->source, $this->options);
		}
		finally
		{
			self::$readerViewBeingBuilt = null;
		}

		$view->becomeViewOf($this, $readerId, $scopeId);
		if ($this->parentProvider instanceof DataProvider)
		{
			$view->setParentProvider($this->parentProvider);
		}

		return $view;
	}

	/**
	 * The provider the view being built (or this view) is of: what that provider read is taken from it, not read anew.
	 * Null for a provider that is no view.
	 */
	final protected function viewedProvider(): ?self
	{
		$view = self::$readerViewBeingBuilt;
		if ($view !== null && get_class($view[0]) === static::class && $view[0]->source === $this->source)
		{
			return $view[0];
		}

		return $this->readerViewOf;
	}

	/** The row of the record the provider of the view being built read, before any cut; null for no view. */
	final protected function rowOfTheViewedProvider(): ?array
	{
		return $this->viewedProvider()?->rowAsFetched;
	}

	/**
	 * In a view: what the provider the view is of made of a value beside its row (an address, the data of a document)
	 * - whether it has the value and the value; an empty value for a field closed to the reader of the view. The view
	 * takes it instead of reading it anew. Null for a provider that is no view: it reads the value itself.
	 *
	 * @return array{0: bool, 1: mixed}|null
	 */
	final protected function valueOfTheViewedProvider(string $name): ?array
	{
		$viewed = $this->viewedProvider();
		if ($viewed === null)
		{
			return null;
		}
		if ($this->readerId !== null && $this->isClosedToReader($name))
		{
			return [true, ''];
		}

		$data = is_array($viewed->data) ? $viewed->data : [];

		return [array_key_exists($name, $data), $data[$name] ?? null];
	}

	private function becomeViewOf(CrmEntityDataProvider $provider, int $readerId, int $scopeId): void
	{
		$this->readerId = $readerId;
		$this->readerScopeId = $scopeId;
		$this->readerViewOf = $provider;
	}

	/**
	 * The row of the record a provider is built on. In the view of a reader it comes without what is closed to
	 * him: the values of the closed fields, the clients of a closed type and the multifields of a closed type.
	 */
	final protected function rowOfReader($row)
	{
		$view = self::$readerViewBeingBuilt;
		$isView = $view !== null && get_class($view[0]) === static::class && $view[0]->source === $this->source;
		if (!$isView)
		{
			$this->rowAsFetched = is_array($row) ? $row : null;
		}
		if (!$isView || !is_array($row) || $row === [])
		{
			return $row;
		}

		self::$readerViewBeingBuilt = null;
		$this->becomeViewOf($view[0], $view[1], $view[2]);

		$entityTypeId = (int)$this->getCrmOwnerType();
		$entityId = is_numeric($this->source) ? (int)$this->source : 0;
		$categoryId = isset($row['CATEGORY_ID']) && $row['CATEGORY_ID'] !== '' ? (int)$row['CATEGORY_ID'] : null;

		// The guard of the hit, told the pipeline the product keeps for the record: no pipeline is read anew.
		$guard = self::guardOfTheHit();
		self::tellThePipelineOf($guard, $entityTypeId, $entityId, $this->readerId);
		$this->closedRowKeys = (new LegacyRowConcealment())->closedRowKeys($entityTypeId, $categoryId, $this->readerId);
		$this->closedClientTypeIds = $guard->closedClientTypeIdsOfRecord($entityTypeId, $entityId, $this->readerId);
		$this->closedCommunicationTypes = $this->closedCommunicationTypesOf($entityTypeId, $entityId);

		// The keys stay and the values go, the way LegacyRowConcealment::withoutClosedValues() cuts a row.
		foreach (array_keys($row) as $key)
		{
			if ($this->isClosedToReader((string)$key))
			{
				$row[$key] = '';
			}
		}

		return $row;
	}

	/**
	 * Whether a field of the provider (the first link of a chain) shows the reader of the view what is closed
	 * to him in the record.
	 */
	private function isClosedToReader(string $name): bool
	{
		$dot = mb_strpos($name, '.');
		if ($dot !== false)
		{
			$name = mb_substr($name, 0, $dot);
		}

		if (
			isset($this->closedRowKeys[$name])
			|| (isset(self::CLIENT_FIELDS[$name]) && isset($this->closedClientTypeIds[self::CLIENT_FIELDS[$name]]))
		)
		{
			return true;
		}

		if (
			$this->closedCommunicationTypes !== []
			&& preg_match(self::COMMUNICATION_FIELD, $name, $matches)
			&& isset($this->closedCommunicationTypes[($matches[1] ?? '') ?: 'IM'])
		)
		{
			return true;
		}

		if ($this->closedRowKeys === [])
		{
			return false;
		}

		foreach ($this->recordFieldNamesOf($name) as $fieldName)
		{
			if (isset($this->closedRowKeys[$fieldName]))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a field of the provider is closed to the user its values are taken for now: the reader of a text or
	 * the author of a document formed in the context of the module of the documents. False for no such user.
	 */
	private function isClosedToTheUserOfValues(string $name): bool
	{
		if ($this->readerId !== null)
		{
			return self::isReaderScopeAlive($this->readerScopeId)
				? $this->isClosedToReader($name)
				: $this->readerViewOf->isClosedToTheUserOfValues($name)
			;
		}

		$view = $this->viewOfReader();

		return $view !== null && $view->isClosedToReader($name);
	}

	/**
	 * Whether the own company of the record is closed to the reader. Its title, requisites and link are then shown
	 * to him nowhere a document is shown, the way a document he forms has none of them; a stored file is not touched.
	 */
	final public function isMyCompanyClosedTo(int $readerId): bool
	{
		return $readerId > 0 && $this->isMyCompanyOfRecordClosedTo($readerId);
	}

	/**
	 * The same answer for a card built once for everybody who listens (a push): its reader is not known, and the own
	 * company closed to somebody in some pipeline of the type is closed to him.
	 */
	final public function isMyCompanyClosedToUnknownReader(): bool
	{
		return self::$textsBeingFilled === 0
			&& static::isChainClosedToReader(['MY_COMPANY'], LegacyHistoryGuard::READER_UNKNOWN, null)
		;
	}

	/**
	 * The own company is one field of the record: the answer is the one of the probe of the pipeline of the row the
	 * provider read, and no view of the provider is built for it. A view, and a provider whose row is not known, answer
	 * by the view.
	 */
	private function isMyCompanyOfRecordClosedTo(int $readerId): bool
	{
		$row = $this->rowAsFetched;
		if ($this->readerId !== null || self::$readerViewBeingBuilt !== null || $row === null)
		{
			return (bool)self::forReader($readerId, fn(): bool => $this->isClosedToTheUserOfValues('MY_COMPANY'));
		}
		if ($row === [])
		{
			return false;
		}

		$categoryId = isset($row['CATEGORY_ID']) && $row['CATEGORY_ID'] !== '' ? (int)$row['CATEGORY_ID'] : null;

		return (bool)static::probeOfReader($readerId, $categoryId)?->isClosedToReader('MY_COMPANY');
	}

	/**
	 * @return list<string> the fields of the record a field of the provider named otherwise is read from
	 */
	private function recordFieldNamesOf(string $name): array
	{
		$names = self::RECORD_FIELDS[$name] ?? [];

		$definition = $this->getGetListParameters()['select'][$name] ?? null;
		$dot = is_string($definition) ? mb_strpos($definition, '.') : false;
		if ($dot === false)
		{
			return $names;
		}

		$referenceName = mb_substr($definition, 0, $dot);
		$key = static::class . '|' . $referenceName;
		if (!isset(self::$recordFieldsOfReferences[$key]))
		{
			try
			{
				$reference = $this->getEntity()->getField($referenceName);
				$condition = $reference instanceof Reference ? $reference->getReference() : null;
			}
			catch (\Throwable)
			{
				$condition = null;
			}
			self::$recordFieldsOfReferences[$key] = self::recordFieldsOfCondition($condition);
		}

		return array_merge($names, self::$recordFieldsOfReferences[$key]);
	}

	/**
	 * @return list<string> the columns of the record (`this.NAME`) a condition of a reference names
	 */
	private static function recordFieldsOfCondition($condition): array
	{
		if (is_string($condition))
		{
			return preg_match('/^\W*this\.(\w+)$/', $condition, $matches) ? [$matches[1]] : [];
		}

		$parts = [];
		if (is_array($condition))
		{
			$parts = array_merge(array_keys($condition), array_values($condition));
		}
		elseif ($condition instanceof ConditionTree)
		{
			$parts = $condition->getConditions();
		}
		elseif ($condition instanceof Condition)
		{
			$parts = [$condition->getColumn(), $condition->getValue()];
		}
		elseif ($condition instanceof ColumnExpression)
		{
			$parts = [$condition->getDefinition()];
		}

		$names = [];
		foreach ($parts as $part)
		{
			$names = array_merge($names, self::recordFieldsOfCondition($part));
		}

		return $names;
	}

	/**
	 * @return array<string, true> the types of the multifield closed to the reader of the view in the record
	 */
	private function closedCommunicationTypesOf(int $holderTypeId, int $holderId): array
	{
		$holders = [\CCrmOwnerType::Lead, \CCrmOwnerType::Contact, \CCrmOwnerType::Company];
		if ($this->readerId === null || $holderId <= 0 || !in_array($holderTypeId, $holders, true))
		{
			return [];
		}

		$guard = self::guardOfTheHit();
		self::tellThePipelineOf($guard, $holderTypeId, $holderId, $this->readerId);
		$closed = $guard->closedCommunicationTypesOfHolders(
			[['ENTITY_TYPE_ID' => $holderTypeId, 'ENTITY_ID' => $holderId]],
			$this->readerId,
		);

		return $closed[$holderTypeId . '|' . $holderId] ?? [];
	}

	/**
	 * The multifields of a record that holds them (by the types), without the types closed to the reader of
	 * the view in that record.
	 */
	final protected function multiFieldsOfReader(array $multiFields, string $holderTypeName, $holderId): array
	{
		if ($this->readerId === null || $multiFields === [])
		{
			return $multiFields;
		}

		return array_diff_key(
			$multiFields,
			$this->closedCommunicationTypesOf(\CCrmOwnerType::ResolveID($holderTypeName), (int)$holderId),
		);
	}

	/**
	 * Whether a placeholder of the provider - a chain of its fields, the first one of this provider - shows the
	 * reader what is closed to him in a record of the pipeline (in some pipeline of the type when it is not known;
	 * the records the chain goes through are asked so). Such a placeholder is not offered to him to substitute,
	 * the way it is not substituted for him in his text. Nothing is closed to a reader the settings never hide
	 * anything from, and he pays nothing for it.
	 *
	 * @internal
	 * @param list<string> $chain
	 * @param array<string, int> $categoryIdsOfLinks the pipelines of the records the first field links to, when known
	 */
	final public static function isChainClosedToReader(
		array $chain,
		int $readerId,
		?int $categoryId,
		array $categoryIdsOfLinks = [],
	): bool
	{
		if ($chain === [])
		{
			return false;
		}

		$probe = static::probeOfReader($readerId, $categoryId);
		if ($probe === null)
		{
			return false;
		}

		$name = (string)array_shift($chain);
		$probe->closedNameAnswers[$name] ??= $probe->isClosedToReader($name);
		if ($probe->closedNameAnswers[$name])
		{
			return true;
		}
		if ($chain === [])
		{
			return false;
		}

		$description = $probe->getFields()[$name] ?? [];
		$nested = $description['PROVIDER'] ?? null;
		// A list of records (a binding user field) goes on through its item: the records of one provider.
		$itemName = $description['OPTIONS']['ITEM_NAME'] ?? null;
		if (isset($description['OPTIONS']['ITEM_PROVIDER']) && $itemName !== null && $chain[0] === $itemName)
		{
			$nested = $description['OPTIONS']['ITEM_PROVIDER'];
			array_shift($chain);
			if ($chain === [])
			{
				return false;
			}
		}

		return is_string($nested)
			&& is_subclass_of($nested, self::class)
			&& $nested::isChainClosedToReader($chain, $readerId, $categoryIdsOfLinks[$name] ?? null)
		;
	}

	/**
	 * A provider of no record that answers which of its fields are closed to the reader in the pipeline; none for
	 * a reader nothing may be closed to.
	 */
	private static function probeOfReader(int $readerId, ?int $categoryId): ?self
	{
		$key = implode('|', [static::class, $categoryId ?? '*', $readerId, AvailabilityService::memoryGeneration()]);
		if (!array_key_exists($key, self::$probesOfReaders))
		{
			self::$probesOfReaders[$key] = null;
			if (!(new LegacyHistoryGuard())->mayCloseAnythingTo($readerId))
			{
				return null;
			}

			$probe = new static(0);
			$entityTypeId = (int)$probe->getCrmOwnerType();
			$concealment = new LegacyRowConcealment();
			$probe->readerId = $readerId;
			$probe->closedRowKeys = $concealment->closedRowKeys($entityTypeId, $categoryId, $readerId);
			foreach (self::CLIENT_FIELDS as $fieldName => $clientTypeId)
			{
				if (isset($probe->closedRowKeys[$fieldName]))
				{
					$probe->closedClientTypeIds[$clientTypeId] = true;
				}
			}
			if (in_array($entityTypeId, [\CCrmOwnerType::Lead, \CCrmOwnerType::Contact, \CCrmOwnerType::Company], true))
			{
				$probe->closedCommunicationTypes = $concealment->closedMultifieldTypeIds(
					$entityTypeId,
					$categoryId,
					$readerId,
				);
			}
			self::$probesOfReaders[$key] = $probe;
		}

		return self::$probesOfReaders[$key];
	}

	public function getTimelineItemIdentifier(): ?ItemIdentifier
	{
		$entityTypeId = (int)$this->getCrmOwnerType();
		$entityId = (int)$this->source;
		if ($entityTypeId > 0 && $entityId > 0)
		{
			return new ItemIdentifier($entityTypeId, $entityId);
		}

		return null;
	}

	/**
	 * Fills a text with the values of a record (a message, a preview): the text is cut for its reader by itself
	 * ({@see self::forReader()}), so a record whose documents are closed to him still fills it.
	 */
	public static function whileFillingText(\Closure $fill)
	{
		self::$textsBeingFilled++;
		try
		{
			return $fill();
		}
		finally
		{
			self::$textsBeingFilled--;
		}
	}

	/**
	 * Whether a document of the record is closed to the reader: a client field (a contact, a company) of the
	 * record is closed to him, the way a letter and a call of the record are. Such a document is neither opened,
	 * downloaded nor made by him. Costs nothing to a reader nothing may be closed to.
	 */
	final public function isDocumentClosedTo(int $readerId): bool
	{
		if (self::$textsBeingFilled > 0 || $readerId <= 0)
		{
			return false;
		}

		return $this->isDocumentOfRecordClosedTo($readerId);
	}

	/**
	 * The same answer for a card built once for everybody who listens (a push): its reader is not known, and every
	 * field that carries a setting is closed to such a reader ({@see LegacyHistoryGuard::READER_UNKNOWN}).
	 */
	final public function isDocumentClosedToUnknownReader(): bool
	{
		if (self::$textsBeingFilled > 0)
		{
			return false;
		}

		return $this->isDocumentOfRecordClosedTo(LegacyHistoryGuard::READER_UNKNOWN);
	}

	private function isDocumentOfRecordClosedTo(int $readerId): bool
	{
		// The manager of the providers keeps a provider for the whole hit: the answer is kept while the settings are.
		$key = $readerId . '|' . AvailabilityService::memoryGeneration();
		if (!array_key_exists($key, $this->documentClosedToReaders))
		{
			$guard = self::guardOfTheHit();
			$record = $guard->mayCloseAnythingTo($readerId) ? $this->recordOfClients() : null;
			$this->documentClosedToReaders[$key] = $record !== null
				&& self::isClientOfRecordClosedTo($guard, $record, $readerId)
			;
		}

		return $this->documentClosedToReaders[$key];
	}

	/**
	 * Whether the documents of a source (the provider and the value a document keeps) are closed to the reader - the
	 * answer of {@see self::isDocumentClosedTo()}. A provider that names its own record by its value (a deal, a lead,
	 * an item of a smart process) is not made for it: making one reads the whole record and its products.
	 */
	final public static function isSourceClosedTo(string $providerClassName, mixed $value, int $readerId): bool
	{
		$record = self::ownRecordOf($providerClassName, $value);
		if ($record === false)
		{
			$provider = self::providerOfSource($providerClassName, $value);

			return $provider !== null && $provider->isDocumentClosedTo($readerId);
		}
		if (self::$textsBeingFilled > 0 || $readerId <= 0 || $record === null)
		{
			return false;
		}

		$guard = self::guardOfTheHit();

		return $guard->mayCloseAnythingTo($readerId) && self::isClientOfRecordClosedTo($guard, $record, $readerId);
	}

	/**
	 * Reads at once the pipelines of the records of the documents of a page the reader is going to be answered about
	 * ({@see self::isSourceClosedTo()}), so that no document of the page reads the pipeline of its record by itself.
	 * Costs nothing to a reader nothing may be closed to.
	 *
	 * @param list<array{0: string, 1: mixed}> $sources the provider and the value of each document of the page
	 */
	final public static function readPipelinesOfSources(array $sources, int $readerId): void
	{
		$guard = self::guardOfTheHit();
		if ($readerId <= 0 || count($sources) < 2 || !$guard->mayCloseAnythingTo($readerId))
		{
			return;
		}

		// A page of its own: the guard keeps the pipelines of this page only.
		self::renewTheGuard(AvailabilityService::memoryGeneration());
		$guard = self::$guardOfTheHit;
		$records = [];
		foreach ($sources as [$providerClassName, $value])
		{
			$record = self::ownRecordOf($providerClassName, $value);
			if ($record === false)
			{
				$record = self::providerOfSource($providerClassName, $value)?->recordOfClients();
			}
			if ($record !== null)
			{
				$records[] = ['ENTITY_TYPE_ID' => $record->getEntityTypeId(), 'ENTITY_ID' => $record->getEntityId()];
			}
		}
		$guard->readPipelinesOfRecords($records, $readerId);
		foreach ($records as $record)
		{
			self::$recordsOfThePage[$record['ENTITY_TYPE_ID'] . '|' . $record['ENTITY_ID']] = true;
		}
		self::$recordsTheGuardKeeps += count($records);
	}

	private static function providerOfSource(string $providerClassName, mixed $value): ?self
	{
		if (!is_a($providerClassName, self::class, true))
		{
			return null;
		}

		$provider = DataProviderManager::getInstance()->getDataProvider($providerClassName, $value);

		return $provider instanceof self ? $provider : null;
	}

	/**
	 * The record of the clients of a document told by its source alone, null for none (a client itself, no record),
	 * false where only the provider tells it (an order, a payment, a provider of several types).
	 */
	private static function ownRecordOf(string $providerClassName, mixed $value): ItemIdentifier|false|null
	{
		$entityTypeId = self::ownRecordTypeOf($providerClassName);
		if ($entityTypeId === null)
		{
			return false;
		}
		$isClient = in_array($entityTypeId, [\CCrmOwnerType::Contact, \CCrmOwnerType::Company], true);
		$entityId = is_numeric($value) ? (int)$value : 0;

		return $isClient || $entityId <= 0 ? null : new ItemIdentifier($entityTypeId, $entityId);
	}

	/**
	 * The entity type of a provider whose record is the entity of its value - the one type the map of CRM gives the
	 * provider, with the record told the way this class tells it; null for any other provider.
	 */
	private static function ownRecordTypeOf(string $providerClassName): ?int
	{
		$key = mb_strtolower(ltrim($providerClassName, '\\'));
		if (!array_key_exists($key, self::$ownRecordTypes))
		{
			$entityTypeIds = [];
			$map = DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvidersMap();
			foreach ($map as $entityTypeId => $mapped)
			{
				if (mb_strtolower(ltrim((string)$mapped, '\\')) === $key)
				{
					$entityTypeIds[] = (int)$entityTypeId;
				}
			}
			$tellsItsRecord = count($entityTypeIds) === 1
				&& class_exists($providerClassName)
				&& is_a($providerClassName, self::class, true)
				&& (new \ReflectionMethod($providerClassName, 'getRecordOfClients'))->class === self::class
				&& (new \ReflectionMethod($providerClassName, 'getTimelineItemIdentifier'))->class === self::class
			;
			self::$ownRecordTypes[$key] = $tellsItsRecord ? $entityTypeIds[0] : null;
		}

		return self::$ownRecordTypes[$key];
	}

	private static function guardOfTheHit(): LegacyHistoryGuard
	{
		$generation = AvailabilityService::memoryGeneration();
		if (
			self::$guardOfTheHit === null
			|| self::$generationOfTheGuard !== $generation
			|| self::$recordsTheGuardKeeps > self::RECORDS_A_GUARD_KEEPS
		)
		{
			self::renewTheGuard($generation);
		}

		return self::$guardOfTheHit;
	}

	private static function renewTheGuard(int $generation): void
	{
		self::$guardOfTheHit = new LegacyHistoryGuard();
		self::$generationOfTheGuard = $generation;
		self::$recordsTheGuardKeeps = 0;
		self::$recordsOfThePage = [];
		self::$recordsClosedToReaders = [];
	}

	/**
	 * Tells the guard the pipeline the record is in now, unless the page read it at once: the product forgets the
	 * pipeline it keeps for a record as soon as the record moves
	 * ({@see \Bitrix\Crm\Service\Factory::getItemCategoryId()}), so the guard answers by the pipeline of now in a long
	 * process too. A record of a type nothing is closed in, and
	 * a reader who is not known, need no pipeline.
	 *
	 * @return string what the answer about the record depends on: its pipeline, or the page
	 */
	private static function tellThePipelineOf(
		LegacyHistoryGuard $guard,
		int $entityTypeId,
		int $entityId,
		int $readerId,
	): string
	{
		if (isset(self::$recordsOfThePage[$entityTypeId . '|' . $entityId]))
		{
			return 'page';
		}
		if (
			$entityId <= 0
			|| $readerId === LegacyHistoryGuard::READER_UNKNOWN
			|| !$guard->mayCloseAnything([$entityTypeId], $readerId)
		)
		{
			return 'any';
		}

		$factory = Container::getInstance()->getFactory($entityTypeId);
		if (!$factory?->isCategoriesSupported())
		{
			return 'any';
		}

		$categoryId = $factory->getItemCategoryId($entityId);
		$guard->rememberPipeline($entityTypeId, $entityId, $categoryId);
		self::$recordsTheGuardKeeps++;

		return 'pipeline ' . ($categoryId ?? 'none');
	}

	private function recordOfClients(): ?ItemIdentifier
	{
		$generation = AvailabilityService::memoryGeneration();
		if (!array_key_exists($generation, $this->recordsOfClients))
		{
			$this->recordsOfClients[$generation] = $this->getRecordOfClients();
		}

		return $this->recordsOfClients[$generation];
	}

	/** One answer for every document of a record: the documents of a timeline ask it once. */
	private static function isClientOfRecordClosedTo(
		LegacyHistoryGuard $guard,
		ItemIdentifier $record,
		int $readerId,
	): bool
	{
		$key = implode('|', [
			$record->getEntityTypeId(),
			$record->getEntityId(),
			$readerId,
			AvailabilityService::memoryGeneration(),
			self::tellThePipelineOf($guard, $record->getEntityTypeId(), $record->getEntityId(), $readerId),
		]);

		return self::$recordsClosedToReaders[$key] ??= $guard->closedClientTypeIdsOfRecord(
			$record->getEntityTypeId(),
			$record->getEntityId(),
			$readerId,
		) !== [];
	}

	/**
	 * The record whose client fields tell the client of the document. A document of a client itself (a contact,
	 * a company) is the one of the record the reader opened, and is not closed by them.
	 */
	protected function getRecordOfClients(): ?ItemIdentifier
	{
		$record = $this->getTimelineItemIdentifier();
		$isClient = in_array($record?->getEntityTypeId(), [\CCrmOwnerType::Contact, \CCrmOwnerType::Company], true);

		return $isClient ? null : $record;
	}

	/** The record an order is made in (a deal, an item of a smart process). */
	final protected static function recordOfOrder(?int $orderId): ?ItemIdentifier
	{
		$owner = (int)$orderId > 0 ? OrderEntityTable::getOwnerByOrderId((int)$orderId) : false;
		if (!is_array($owner) || (int)$owner['OWNER_TYPE_ID'] <= 0 || (int)$owner['OWNER_ID'] <= 0)
		{
			return null;
		}

		return new ItemIdentifier((int)$owner['OWNER_TYPE_ID'], (int)$owner['OWNER_ID']);
	}

	/**
	 * @return mixed
	 */
	abstract protected function getUserFieldEntityID();

	public function onDocumentCreate(Document $document)
	{
		$userId = $this->getDocumentUserId($document);
		Loc::loadLanguageFile(__FILE__);
		$text = Loc::getMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_COMMENT', ['#TITLE#' => htmlspecialcharsbx($document->getTitle())]);
		$timelineIdentifier = $this->getTimelineItemIdentifier();
		$entityTypeId = $timelineIdentifier ? $timelineIdentifier->getEntityTypeId() : $this->getCrmOwnerType();
		$entityId = $timelineIdentifier ? $timelineIdentifier->getEntityId() : $this->source;
		$entryID = DocumentEntry::create([
			'TEXT' => $text,
			'AUTHOR_ID' => $userId,
			'BINDINGS' => [
				[
					'ENTITY_TYPE_ID' => $entityTypeId,
					'ENTITY_ID' => $entityId,
				]
			],
			'TYPE_CATEGORY_ID' => TimelineType::CREATION,
		], $document->ID);
		if($entryID > 0)
		{
			$saveData = array(
				'COMMENT' => $text,
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $entityId,
				'USER_ID' => $userId,
				'DOCUMENT_ID' => $document->ID,
			);
			DocumentController::getInstance()->onCreate($entryID, $saveData);
		}

		//call automation trigger
		if (CreationMethod::isDocumentCreatedByPublic($document) || CreationMethod::isDocumentCreatedByRest($document))
		{
			$template = $document->getTemplate();
			DocumentCreateTrigger::execute(
				[
					['OWNER_TYPE_ID' => $this->getCrmOwnerType(), 'OWNER_ID' => $this->source]
				],
				['TEMPLATE_ID' => $template->ID]
			);
		}
	}

	/**
	 * @param Document $document
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function onDocumentDelete(Document $document)
	{
		$entries = DocumentEntry::getListByDocumentId($document->ID);
		foreach($entries as $entry)
		{
			$timelineIdentifier = $this->getTimelineItemIdentifier();
			$entityTypeId = $timelineIdentifier ? $timelineIdentifier->getEntityTypeId() : $this->getCrmOwnerType();
			$entityId = $timelineIdentifier ? $timelineIdentifier->getEntityId() : $this->source;
			DocumentController::getInstance()->onDelete($entry['ID'], [
				'TYPE_CATEGORY_ID' => (int)$entry['TYPE_CATEGORY_ID'],
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $entityId,
			]);
		}
	}

	/**
	 * @param Document $document
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function onDocumentUpdate(Document $document)
	{
		Loc::loadLanguageFile(__FILE__);
		$timelineIdentifier = $this->getTimelineItemIdentifier();
		$entityTypeId = $timelineIdentifier ? $timelineIdentifier->getEntityTypeId() : $this->getCrmOwnerType();
		$entityId = $timelineIdentifier ? $timelineIdentifier->getEntityId() : $this->source;
		$entries = DocumentEntry::getListByDocumentId($document->ID);
		foreach($entries as $entry)
		{
			if($entry['TYPE_CATEGORY_ID'] === TimelineType::MODIFICATION)
			{
				$text = Loc::getMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_PULIC_LINK_VIEWED', ['#TITLE#' => htmlspecialcharsbx($document->getTitle())]);
			}
			else
			{
				$text = Loc::getMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_COMMENT', ['#TITLE#' => htmlspecialcharsbx($document->getTitle())]);
			}
			if($entry['COMMENT'] != $text)
			{
				$entry['COMMENT'] = $text;
				DocumentEntry::update($entry['ID'], $entry);
			}
			$saveData = array(
				'TITLE' => $document->getTitle(),
				'ENTITY_TYPE_ID' => $entityTypeId,
				'ENTITY_ID' => $entityId,
				'USER_ID' => $this->getDocumentUserId($document),
				'DOCUMENT_ID' => $document->ID,
			);
			DocumentController::getInstance()->onUpdate($entry['ID'], $saveData);
		}
	}

	/**
	 * @param Document $document
	 * @param bool $isFirstTime
	 */
	public function onPublicView(Document $document, bool $isFirstTime = false)
	{
		//call automation trigger
		$template = $document->getTemplate();

		DocumentViewTrigger::execute(
			[
				['OWNER_TYPE_ID' => $this->getCrmOwnerType(), 'OWNER_ID' => $this->source]
			],
			['TEMPLATE_ID' => $template->ID]
		);

		if($isFirstTime)
		{
			$timelineIdentifier = $this->getTimelineItemIdentifier();
			$entityTypeId = $timelineIdentifier ? $timelineIdentifier->getEntityTypeId() : $this->getCrmOwnerType();
			$entityId = $timelineIdentifier ? $timelineIdentifier->getEntityId() : $this->source;
			$text = Loc::getMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_PULIC_LINK_VIEWED', ['#TITLE#' => htmlspecialcharsbx($document->getTitle())]);
			$entryId = DocumentEntry::create([
				'TEXT' => $text,
				'BINDINGS' => [
					[
						'ENTITY_TYPE_ID' => $entityTypeId,
						'ENTITY_ID' => $entityId,
					],
				],
				'TYPE_CATEGORY_ID' => TimelineType::MODIFICATION,
				'AUTHOR_ID' => DocumentEntry::getDocumentCreatedEntryAuthorId($document->ID),
			], $document->ID);

			if($entryId > 0)
			{
				DocumentController::getInstance()->sendPullEventOnAdd(
					new ItemIdentifier($entityTypeId, $entityId),
					$entryId
				);
			}
		}
	}

	/**
	 * @param Document $document
	 * @return int
	 */
	protected function getDocumentUserId(Document $document)
	{
		if(method_exists($document, 'getUserId'))
		{
			$userId = $document->getUserId();
		}
		else
		{
			$userId = \CCrmSecurityHelper::GetCurrentUserID();
		}

		return $userId;
	}

	/**
	 * @return array
	 */
	public function getFields()
	{
		if($this->fields === null)
		{
			$fields = array_merge(parent::getFields(), $this->getCommonFields());

			if ($this->isLightMode())
			{
				unset($fields[static::QR_CODE_FIELD_NAME]);
			}

			$this->fields = $fields;
			$fields = $this->getUserFields();
			$this->fields = array_merge($this->fields, $fields);
			foreach($this->fields as $placeholder => $field)
			{
				if(mb_substr($placeholder, 0, 3) === 'UF_')
				{
					if(mb_substr($placeholder, -7) === '_SINGLE')
					{
						unset($this->fields[$placeholder]);
					}
					else
					{
						$this->userFieldDescriptions[$placeholder] = $this->fields[$placeholder]['DESCRIPTION'] ?? '';
						unset($this->fields[$placeholder]['DESCRIPTION']);
					}
				}
			}
		}

		return $this->fieldsOfReader($this->fields);
	}

	protected function fetchData()
	{
		$wasAlreadyLoaded = $this->isLoaded();
		if ($this->data === null)
		{
			// A view reads no record: it is cut from the row its provider read.
			$this->data = $this->rowOfTheViewedProvider();
		}

		parent::fetchData();

		if (!$wasAlreadyLoaded)
		{
			$this->data = $this->rowOfReader($this->data);
			$this->convertBBFieldsToHtml();
		}
	}

	/**
	 * @internal
	 *
	 * @todo support bb code rendering in \Bitrix\DocumentGenerator\Document::process
	 */
	final protected function convertBBFieldsToHtml(): void
	{
		if (!\CCrmOwnerType::isUseFactoryBasedApproach($this->getCrmOwnerType()))
		{
			return;
		}

		$factory = Container::getInstance()->getFactory($this->getCrmOwnerType());

		if ($factory)
		{
			foreach ($factory->getFieldsCollection()->getFieldsByType(Field::TYPE_TEXT) as $field)
			{
				if ($field->getValueType() === Field::VALUE_TYPE_BB)
				{
					$fieldName = $factory->getEntityFieldNameByMap($field->getName());

					if (!empty($this->data[$fieldName]))
					{
						$this->data[$fieldName] = TextHelper::convertBbCodeToHtml(
							TextHelper::removeParagraphs($this->data[$fieldName]),
						);
					}
				}
			}
		}
	}

	protected function isEnableMyCompany(): bool
	{
		if (!$this->isLightMode())
		{
			return true;
		}

		return isset($this->options['enableMyCompany']) && $this->options['enableMyCompany'] === true;
	}

	public function getCommonFields(): array
	{
		$fields = [];
		$dataProviderManager = DataProviderManager::getInstance();

		if ($this->isEnableMyCompany())
		{
			$fields['MY_COMPANY'] = [
				'PROVIDER' => Company::class,
				'VALUE' => [$this, 'getMyCompanyId'],
				'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_MY_COMPANY_TITLE'),
				'OPTIONS' => [
					'MY_COMPANY' => 'Y',
					'VALUES' => [
						'REQUISITE' => $this->getMyCompanyRequisiteId(),
						'BANK_DETAIL' => $this->getMyCompanyBankDetailId(),
					],
					'isLightMode' => true,
				],
			];
		}

		$fields['REQUISITE'] = [
			'PROVIDER' => Requisite::class,
			'VALUE' => [$this, 'getRequisiteId'],
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CUSTOMER_REQUISITE_TITLE'),
		];
		$fields['BANK_DETAIL'] = [
			'PROVIDER' => BankDetail::class,
			'VALUE' => [$this, 'getBankDetailId'],
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_BANK_DETAIL_TITLE'),
		];
		$fields[static::QR_CODE_FIELD_NAME] = [
			'TYPE' => static::FIELD_TYPE_IMAGE,
			'VALUE' => [$this, 'getPaymentQrCode'],
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_PAYMENT_QR_CODE_TITLE'),
		];

		$fields['COMPANY'] = [
			'PROVIDER' => Company::class,
			'VALUE' => [$this, 'getCompanyId'],
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_COMPANY_TITLE'),
			'OPTIONS' => [
				'DISABLE_MY_COMPANY' => true,
				'VALUES' => [
					'REQUISITE' => $dataProviderManager->getValueFromList($this->getRequisiteId(), true),
					'BANK_DETAIL' => $dataProviderManager->getValueFromList($this->getBankDetailId(), true),
				],
				'isLightMode' => true,
			]
		];
		$fields['CONTACT'] = [
			'PROVIDER' => Contact::class,
			'VALUE' => [$this, 'getContactId'],
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CONTACT_TITLE'),
			'OPTIONS' => [
				'DISABLE_MY_COMPANY' => true,
				'isLightMode' => true,
			],
		];

		$fields['ASSIGNED'] = [
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_ASSIGNED_TITLE'),
			'VALUE' => [$this, 'getAssignedId'],
			'PROVIDER' => User::class,
			'OPTIONS' => [
				'FORMATTED_NAME_FORMAT' => [
					'format' => static::getNameFormat(),
				]
			]
		];

		$fields['CLIENT_PHONE'] = [
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CLIENT_PHONE_TITLE'),
			'VALUE' => [$this, 'getClientPhone'],
			'TYPE' => 'PHONE',
			'FORMAT' => [
				'mfirst' => true,
			],
		];
		$fields['CLIENT_EMAIL'] = [
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CLIENT_EMAIL_TITLE'),
			'VALUE' => [$this, 'getClientEmail'],
			'FORMAT' => [
				'mfirst' => true,
			],
		];
		$fields['CLIENT_WEB'] = [
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CLIENT_WEB_TITLE'),
			'VALUE' => [$this, 'getClientWeb'],
			'FORMAT' => [
				'mfirst' => true,
			],
		];
		$fields['CLIENT_NAME'] = [
			'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_CLIENT_NAME'),
			'VALUE' => [$this, 'getClientName'],
		];

		if($this->hasLeadField())
		{
			$fields['LEAD'] = [
				'TITLE' => GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_LEAD_TITLE'),
				'PROVIDER' => Lead::class,
				'VALUE' => 'LEAD_ID',
				'OPTIONS' => [
					'isLightMode' => true,
				],
			];
		}

		return $fields;
	}

	/**
	 * @return array
	 */
	public function getUserFields()
	{
		$result = [];

		$manager = $this->getCrmUserTypeManager();
		if(!$manager)
		{
			return $result;
		}

		$crmOwnerTypeProvidersMap = DocumentGeneratorManager::getInstance()->getCrmOwnerTypeProvidersMap(false);
		$enumerationFields = [];
		$fields = $this->userFieldsOf($manager, $this->getSource());
		foreach($fields as $code => $field)
		{
			if(!isset($this->getAvailableUserFieldTypes()[$field['USER_TYPE_ID']]))
			{
				if(isset($this->fields[$code]))
				{
					unset($this->fields[$code]);
				}
				continue;
			}
			$result[$code] = [
				'TITLE' => $field['EDIT_FORM_LABEL'],
				'VALUE' => [$this, 'getUserFieldValue'],
				'DESCRIPTION' => $field,
			];
			if($field['USER_TYPE_ID'] === 'file')
			{
				$result[$code]['TYPE'] = DataProvider::FIELD_TYPE_IMAGE;
			}
			elseif($field['USER_TYPE_ID'] === 'enumeration')
			{
				$enumerationFields[] = $field;
			}
			elseif($field['USER_TYPE_ID'] === 'employee')
			{
				if($field['MULTIPLE'] === 'Y')
				{
					$result[$code]['PROVIDER'] = DataProvider\ArrayDataProvider::class;
					$result[$code]['ITEM_IDS'] = 'getUserFieldItemIds';
					$result[$code]['OPTIONS'] = [
						'ITEM_PROVIDER' => User::class,
						'ITEM_NAME' => 'ITEM',
						'ITEM_OPTIONS' => [
							'isLightMode' => true,
						],
					];
					$result[$code]['DESCRIPTION'] = $field;
				}
				else
				{
					$result[$code]['PROVIDER'] = User::class;
				}
			}
			elseif($field['USER_TYPE_ID'] === 'date')
			{
				$result[$code]['TYPE'] = static::FIELD_TYPE_DATE;
			}
			elseif($field['USER_TYPE_ID'] === 'datetime')
			{
				$result[$code]['TYPE'] = static::FIELD_TYPE_DATE;
				$result[$code]['FORMAT'] = ['format' => Type\DateTime::getFormat(DataProviderManager::getInstance()->getCulture())];
			}
			elseif($field['USER_TYPE_ID'] === 'crm' && !$this->isLightMode())
			{
				$provider = null;
				$entityTypes = [];
				$field['SETTINGS'] = (array)$field['SETTINGS'];
				foreach ($field['SETTINGS'] as $entityName => $isEnabled)
				{
					if ($isEnabled !== 'Y')
					{
						continue;
					}
					$entityTypeId = \CCrmOwnerType::ResolveID($entityName);
					if ($entityTypeId > 0)
					{
						$entityTypes[] = $entityTypeId;
					}
				}
				$isCrmPrefix = (count($entityTypes) > 1);
				if (
					(
						$isCrmPrefix
						|| (!is_numeric($field['VALUE']))
					)
					&& $field['VALUE'] !== false
					&& !is_array($field['VALUE'])
				)
				{
					$parts = explode('_', $field['VALUE']);
					if (count($parts) === 2)
					{
						$field['VALUE'] = $parts[1];
						$ownerTypeId = \CCrmOwnerType::ResolveID($parts[0]);
					}
					else
					{
						$field['VALUE'] = 0;
						$ownerTypeId = '';
					}
				}
				else
				{
					$ownerTypeId = $entityTypes[0];
				}
				if($ownerTypeId > 0)
				{
					if(isset($crmOwnerTypeProvidersMap[$ownerTypeId]))
					{
						$provider = $crmOwnerTypeProvidersMap[$ownerTypeId];
					}
				}
				if($provider)
				{
					if($field['MULTIPLE'] === 'Y')
					{
						$result[$code]['PROVIDER'] = DataProvider\ArrayDataProvider::class;
						$result[$code]['ITEM_IDS'] = 'getUserFieldItemIds';
						$result[$code]['OPTIONS'] = [
							'ITEM_PROVIDER' => $provider,
							'ITEM_NAME' => 'ITEM',
							'ITEM_OPTIONS' => [
								'DISABLE_MY_COMPANY' => true,
								'isLightMode' => true,
							],
						];
						$result[$code]['DESCRIPTION'] = $field;
					}
					else
					{
						$result[$code]['PROVIDER'] = $provider;
						$result[$code]['OPTIONS']['isLightMode'] = true;
						$result[$code]['DESCRIPTION'] = $field;
					}
				}
			}
			elseif($field['USER_TYPE_ID'] === 'money')
			{
				$result[$code]['TYPE'] = Money::class;
			}
		}

		$enumInfos = \CCrmUserType::PrepareEnumerationInfos($enumerationFields);
		foreach($enumInfos as $placeholder => $data)
		{
			foreach($data as $enum)
			{
				$result[$placeholder]['DESCRIPTION']['DATA'][$enum['ID']] = $enum['VALUE'];
			}
		}

		$alternativeUserFieldNames = $this->getAlternativeUserFieldNames(array_keys($result));
		foreach($alternativeUserFieldNames as $placeholder => $alternatives)
		{
			foreach($alternatives as $alternative)
			{
				if(!isset($result[$alternative]))
				{
					$result[$alternative] = [
						'TITLE' => $result[$placeholder]['TITLE'],
						'VALUE' => $placeholder,
						'OPTIONS' => [
							'COPY' => $placeholder,
						]
					];
				}
			}
		}

		return $result;
	}

	public function getUserFieldItemIds($placeholder = null): ?array
	{
		if (!is_string($placeholder) || !isset($this->fields[$placeholder]))
		{
			return null;
		}

		$field = $this->userFieldDescriptions[$placeholder] ?? null;
		if (
			!is_array($field)
			|| ($field['MULTIPLE'] ?? null) !== 'Y'
			|| !in_array($field['USER_TYPE_ID'] ?? null, ['crm', 'employee'], true)
			|| ($this->fields[$placeholder]['PROVIDER'] ?? null) !== DataProvider\ArrayDataProvider::class
		)
		{
			return null;
		}

		$value = $field['VALUE'] ?? null;
		if (!is_array($value) || $value === [])
		{
			return null;
		}

		$itemProvider = $this->fields[$placeholder]['OPTIONS']['ITEM_PROVIDER'] ?? null;
		if (!is_string($itemProvider) || !DataProviderManager::checkProviderName($itemProvider))
		{
			return [];
		}

		$result = [];
		foreach ($value as $item)
		{
			if ($field['USER_TYPE_ID'] === 'crm' && !is_numeric($item))
			{
				$parts = explode('_', $item);
				$item = $parts[1] ?? null;
			}

			$itemId = (int)($item ?? 0);
			if ($itemId > 0)
			{
				$result[] = $itemId;
			}
		}

		return $result;
	}

	/**
	 * Returns the user field placeholders getFields() puts into $this->userFieldDescriptions,
	 * without loading the field values.
	 *
	 * @return string[]
	 */
	protected function getUserFieldPlaceholders(): array
	{
		$names = array_diff(array_keys($this->getEntity()->getFields()), $this->getHiddenFields());
		$placeholders = array_fill_keys($names, true);

		$manager = $this->getCrmUserTypeManager();
		if ($manager)
		{
			$supportedNames = [];
			foreach ($this->userFieldsOf($manager, 0) as $name => $field)
			{
				if (isset($this->getAvailableUserFieldTypes()[$field['USER_TYPE_ID']]))
				{
					$supportedNames[] = $name;
					$placeholders[$name] = true;
				}
				else
				{
					unset($placeholders[$name]);
				}
			}

			foreach ($this->getAlternativeUserFieldNames($supportedNames) as $alternatives)
			{
				$placeholders += array_fill_keys($alternatives, true);
			}
		}

		return array_values(array_filter(
			array_keys($placeholders),
			static fn(string $name): bool => str_starts_with($name, 'UF_') && !str_ends_with($name, '_SINGLE'),
		));
	}

	/**
	 * @param array $placeholders
	 * @return array
	 */
	protected function getAlternativeUserFieldNames(array $placeholders)
	{
		$result = [];

		if(empty($placeholders))
		{
			return $result;
		}

		$map = $this->getFullMap();
		foreach($map as $item)
		{
			foreach($placeholders as $placeholder)
			{
				if(isset($item[$placeholder]))
				{
					foreach($item as $name => $t)
					{
						if($name != $placeholder)
						{
							$result[$placeholder][] = $name;
						}
					}
				}
			}
		}

		return $result;
	}

	/**
	 * @return array
	 */
	protected function getFullMap()
	{
		static $result = null;
		if($result === null)
		{
			$result = [];

			$maps = EntityConversionMapTable::getList(['select' => ['DATA']]);
			while($map = $maps->fetch())
			{
				$data = unserialize($map['DATA'], [
					'allowed_classes' => false,
				]);
				if(!is_array($data) || !isset($data['items']) || !is_array($data['items']) || empty($data['items']))
				{
					continue;
				}

				foreach($data['items'] as $item)
				{
					if(isset($item['srcField']) && isset($item['dstField']) && !empty($item['srcField']) && !empty($item['dstField']))
					{
						$isFound = false;
						foreach($result as &$items)
						{
							if(isset($items[$item['srcField']]) || isset($items[$item['dstField']]))
							{
								$isFound = true;
								$items[$item['dstField']] = true;
								$items[$item['srcField']] = true;
							}
						}
						if(!$isFound)
						{
							$result[] = [
								$item['dstField'] => true,
								$item['srcField'] => true,
							];
						}
					}
				}
			}
		}

		return $result;
	}

	/**
	 * @param string $placeholder
	 * @return null
	 */
	public function getUserFieldValue($placeholder = null)
	{
		if (!$placeholder || !isset($this->fields[$placeholder]))
		{
			return null;
		}

		$field = $this->userFieldDescriptions[$placeholder];

		$value = $field['VALUE'];
		if (!$value && !in_array($field['USER_TYPE_ID'], ['boolean', 'date'], true))
		{
			return $value;
		}

		if ($field['USER_TYPE_ID'] === 'file')
		{
			if (is_array($value))
			{
				$value = \CFile::GetPath(reset($value));
			}
			else
			{
				$value = \CFile::GetPath($value);
			}
		}
		elseif ($field['USER_TYPE_ID'] === 'enumeration')
		{
			if (!isset($field['DATA']))
			{
				$value = null;
			}
			elseif (is_array($value))
			{
				$result = [];
				foreach ($value as $item)
				{
					$result[] = $field['DATA'][$item];
				}
				$value = $result;
			}
			else
			{
				$value = $field['DATA'][$value];
			}
		}
		elseif ($field['USER_TYPE_ID'] === 'date')
		{
			$value = is_array($value)
				? array_map([$this, 'createDate'], $value)
				: $this->createDate($value)
			;
		}
		elseif ($field['USER_TYPE_ID'] === 'datetime')
		{
			// the field descriptions may be built before the template region applies, so take the format now
			$options = ['format' => Type\DateTime::getFormat(DataProviderManager::getInstance()->getCulture())];
			$value = is_array($value)
				? array_map(static fn($item) => new DateTime($item, $options), array_values(array_filter($value)))
				: new DateTime($value, $options)
			;
		}
		elseif ($field['USER_TYPE_ID'] === 'money')
		{
			$result = null;
			if (!is_array($value))
			{
				$parts = explode('|', $value);
				$result = new Money($parts[0], ['CURRENCY_ID' => $parts[1]]);
			}
			else
			{
				$result = [];
				foreach($value as $val)
				{
					$parts = explode('|', $val);
					$result[] = new Money($parts[0], ['CURRENCY_ID' => $parts[1]]);
				}
			}
			$value = $result;
		}
		elseif ($field['USER_TYPE_ID'] === 'boolean')
		{
			if ($value)
			{
				$value = DataProviderManager::getInstance()->getLangPhraseValue($this, 'UF_TYPE_BOOLEAN_YES');
			}
			else
			{
				$value = DataProviderManager::getInstance()->getLangPhraseValue($this, 'UF_TYPE_BOOLEAN_NO');
			}
		}
		elseif ($field['USER_TYPE_ID'] === 'address')
		{
			$result = [];
			if (is_array($value))
			{
				foreach ($value as $val)
				{
					if (mb_strpos($val, '|') !== false)
					{
						$array = explode('|', $val);
						$val = $array[0];
					}
					$result[] = $val;
				}
			}
			else
			{
				if (mb_strpos($value, '|') !== false)
				{
					$array = explode('|', $value);
					$value = $array[0];
				}
				$result = $value;
			}

			$value = $result;
		}
		elseif ($field['USER_TYPE_ID'] === 'iblock_element')
		{
			$value = null;
			if (Loader::includeModule('iblock') && !empty($field['VALUE']))
			{
				$value = [];
				$elements = ElementTable::getList([
					'select' => ['NAME'],
					'filter' => ['ID' => $field['VALUE']]
				]);
				while($element = $elements->fetch())
				{
					$value[] = $element['NAME'];
				}
			}
		}
		elseif ($field['USER_TYPE_ID'] === 'crm' && is_array($value))
		{
			if ($field['MULTIPLE'] === 'Y' && $this->fields[$placeholder]['PROVIDER'] && $this->fields[$placeholder]['PROVIDER'] === DataProvider\ArrayDataProvider::class)
			{
				$result = [];
				foreach ($value as $val)
				{
					if (!is_numeric($val))
					{
						[, $val] = explode('_', $val);
					}

					$val = (int)($val ?? 0);
					if ($val > 0)
					{
						$provider = DataProviderManager::getInstance()->getDataProvider(
							$this->fields[$placeholder]['OPTIONS']['ITEM_PROVIDER'],
							$val,
							$this->fields[$placeholder]['OPTIONS']['ITEM_OPTIONS'],
							$this
						);

						if ($provider)
						{
							$result[] = $provider;
						}
					}
				}
				$value = $result;
			}
			else
			{
				$value = reset($value);
			}
		}
		elseif ($field['USER_TYPE_ID'] === 'employee' && is_array($value))
		{
			if ($field['MULTIPLE'] === 'Y' && $this->fields[$placeholder]['PROVIDER'] && $this->fields[$placeholder]['PROVIDER'] === DataProvider\ArrayDataProvider::class)
			{
				$result = [];
				foreach ($value as $val)
				{
					$val = (int)($val ?? 0);
					if ($val > 0)
					{
						$provider = DataProviderManager::getInstance()->getDataProvider(
							$this->fields[$placeholder]['OPTIONS']['ITEM_PROVIDER'],
							$val,
							$this->fields[$placeholder]['OPTIONS']['ITEM_OPTIONS'],
							$this);
						if ($provider)
						{
							$result[] = $provider;
						}
					}
				}
				$value = $result;
			}
			else
			{
				$value = reset($value);
			}
		}

		return $value;
	}

	protected function createDate(mixed $value): ?Type\Date
	{
		return DateOnlyParser::createForCurrentDocument()->parse($value);
	}

	/**
	 * @return \CCrmUserType
	 */
	protected function getCrmUserTypeManager()
	{
		$userFieldEntityId = $this->getUserFieldEntityID();
		if($this->crmUserTypeManager === null && !empty($userFieldEntityId))
		{
			global $USER_FIELD_MANAGER;
			$this->crmUserTypeManager = new \CCrmUserType($USER_FIELD_MANAGER, $userFieldEntityId);
		}

		return $this->crmUserTypeManager;
	}

	/**
	 * The user fields of the entity with their values in the record. A text the service sends has no reader: its
	 * fields are not filtered by their visibility for the user of the hit.
	 */
	private function userFieldsOf(object $manager, $entityId): array
	{
		if (!$this->isOfServiceText() || !$manager instanceof \CCrmUserType)
		{
			return $manager->GetEntityFields($entityId);
		}

		$managerWithoutVisibility = new class($manager) extends \CCrmUserType
		{
			public function __construct(\CCrmUserType $manager)
			{
				parent::__construct($manager->cUFM, $manager->sEntityID, $manager->options);
			}

			protected function postFilterAccessCheck(array $userFields, ?int $userId): array
			{
				return $userFields;
			}
		};

		return $managerWithoutVisibility->GetEntityFields($entityId);
	}

	/**
	 * @return array|null
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Exception
	 */
	protected function getLinkData()
	{
		if($this->linkData === null)
		{
			$this->linkData = EntityLink::getByEntity($this->getCrmOwnerType(), $this->getSource());
		}

		return $this->linkData;
	}

	/**
	 * @return array
	 */
	protected function getAvailableUserFieldTypes()
	{
		return [
			'string' => 'string',
			'integer' => 'integer',
			'enumeration' => 'enumeration',
			'file' => 'file',
			'url' => 'url',
			'date' => 'date',
			'datetime' => 'datetime',
			'money' => 'money',
			'boolean' => 'boolean',
			'double' => 'double',
			'crm' => 'crm',
			'employee' => 'employee',
			'address' => 'address',
			'iblock_element' => 'iblock_element',
		];
	}

	/**
	 * @return int|string
	 */
	public function getSelfCompanyId()
	{
		$options = $this->getOptions();
		$myCompanyId = null;
		if (isset($options['VALUES']['MY_COMPANY']))
		{
			$myCompanyId = (int) $options['VALUES']['MY_COMPANY'];
		}
		if (!$myCompanyId)
		{
			$dataProviderManager = DataProviderManager::getInstance();
			$myCompany = $dataProviderManager->getValueFromList($dataProviderManager->getDataProviderValue($this, 'MY_COMPANY'));
			if ($myCompany instanceof DataProvider)
			{
				$myCompanyId = (int) $myCompany->getSource();
			}
			else
			{
				$myCompanyId = (int) $myCompany;
			}
		}
		if($myCompanyId > 0)
		{
			return $myCompanyId;
		}

		return '';
	}

	/**
	 * @return int
	 */
	public function getSelfId()
	{
		return $this->getSource();
	}

	/**
	 * @return string
	 */
	public function getHash()
	{
		return 'COMPANY_ID_' . $this->getSelfCompanyId();
	}

	/**
	 * @return int|string
	 */
	public function getClientId()
	{
		$id = '';

		$company = $this->getValue('COMPANY');
		if($company instanceof DataProvider)
		{
			$id = $company->getSource();
		}
		if(!$id)
		{
			$contact = $this->getValue('CONTACT');
			if($contact instanceof DataProvider)
			{
				$id = $contact->getSource();
			}
		}

		return $id;
	}

	/**
	 * @return array
	 */
	public function getEmailCommunication()
	{
		$result = [];
		$company = $this->getValue('COMPANY');
		if($company instanceof Company)
		{
			$email = $company->getValue('EMAIL_WORK');
			if(!$email)
			{
				$email = $company->getValue('EMAIL_HOME');
			}
			$result[] = [
				'entityType' => 'COMPANY',
				'entityId' => $company->getSource(),
				'entityTitle' => $company->getValue('TITLE'),
				'type' => 'EMAIL',
				'value' => $email,
			];
		}
		$contact = $this->getValue('CONTACT');
		if($contact instanceof Contact)
		{
			if(!$email)
			{
				$email = $contact->getValue('EMAIL_WORK');
			}
			if(!$email)
			{
				$email = $contact->getValue('EMAIL_HOME');
			}
			$result[] = [
				'entityType' => 'CONTACT',
				'entityId' => $contact->getSource(),
				'entityTitle' => $contact->getValue('FORMATTED_NAME'),
				'type' => 'EMAIL',
				'value' => $email,
			];
		}

		return $result;
	}

	/**
	 * @return int
	 */
	protected function getMyCompanyRequisiteId()
	{
		if($this->myCompanyRequisiteIds === null)
		{
			if($this->isLoaded())
			{
				$this->myCompanyRequisiteIds = $this->loadMyCompanyRequisiteData(
					'MY_COMPANY.REQUISITE',
					'MC_REQUISITE_ID',
				);
			}
		}

		return $this->myCompanyRequisiteIds;
	}

	/**
	 * @return int
	 */
	protected function getMyCompanyBankDetailId()
	{
		if($this->myCompanyBankDetailIds === null)
		{
			if($this->isLoaded())
			{
				$this->myCompanyBankDetailIds = $this->loadMyCompanyRequisiteData(
					'MY_COMPANY.BANK_DETAIL',
					'MC_BANK_DETAIL_ID',
				);
			}
		}

		return $this->myCompanyBankDetailIds;
	}

	/**
	 * @param string $optionValuePlaceholder
	 * @param string $entityLinkPlaceholder
	 * @return int|string
	 */
	private function loadMyCompanyRequisiteData(string $optionValuePlaceholder, string $entityLinkPlaceholder)
	{
		if (!empty($this->getOptions()['VALUES'][$optionValuePlaceholder]))
		{
			return (int)$this->getOptions()['VALUES'][$optionValuePlaceholder];
		}

		$linkData = $this->getLinkData();
		if (is_array($linkData) && isset($linkData[$entityLinkPlaceholder]) && $linkData[$entityLinkPlaceholder] > 0)
		{
			return (int)$linkData[$entityLinkPlaceholder];
		}

		$requisiteLink = EntityLink::getDefaultMyCompanyRequisiteLink();
		if (isset($requisiteLink[$entityLinkPlaceholder]) && $requisiteLink[$entityLinkPlaceholder] > 0)
		{
			return (int)$requisiteLink[$entityLinkPlaceholder];
		}

		return '';
	}

	/**
	 * @return int|array
	 */
	public function getRequisiteId()
	{
		if ($this->requisiteIds === null)
		{
			$this->requisiteIds = '';
			if ($this->isLoaded())
			{
				$requisiteId = false;
				if (isset($this->data['REQUISITE']) && $this->data['REQUISITE'] instanceof DataProvider)
				{
					$requisite = $this->data['REQUISITE'];
					/** @var DataProvider $requisite */
					$requisiteId = $requisite->getSource();
				}
				elseif (!empty($this->getOptions()['VALUES']['REQUISITE']))
				{
					$requisiteId = DataProviderManager::getInstance()->getValueFromList(
						$this->getOptions()['VALUES']['REQUISITE'],
						true
					);
				}
				else
				{
					$linkData = $this->getLinkData();
					if (
						is_array($linkData)
						&& isset($linkData['REQUISITE_ID'])
						&& $linkData['REQUISITE_ID'] > 0
					)
					{
						$requisiteId = $linkData['REQUISITE_ID'];
					}
				}

				$entityTypeId = \CCrmOwnerType::Company;
				$entityId = $this->getCompanyId();
				if (!$entityId)
				{
					$entityId = $this->getContactId();
					$entityTypeId = \CCrmOwnerType::Contact;
				}

				while ($entityId instanceof CrmEntityDataProvider)
				{
					$entityId = $entityId->getSource();
				}

				if (!is_numeric($entityId))
				{
					$entityId = 0;
				}

				$entityId = (int)$entityId;
				if ($entityId > 0)
				{
					/** @var EntityRequisite $entityRequisite */
					$entityRequisite = EntityRequisite::getSingleInstance();
					if (!$requisiteId)
					{
						$settings = $entityRequisite->loadSettings($entityTypeId, $entityId);
						if (isset($settings['REQUISITE_ID_SELECTED']) && $settings['REQUISITE_ID_SELECTED'] > 0)
						{
							$defRequisiteId = (int)$settings['REQUISITE_ID_SELECTED'];
							if ($entityRequisite->exists($defRequisiteId))
							{
								$requisiteId = $defRequisiteId;
							}
						}
					}
					$requisites = $entityRequisite->getList([
						'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
						'filter' => [
							'=ENTITY_TYPE_ID' => $entityTypeId,
							'=ENTITY_ID' => $entityId,
						],
						'select' => [
							'ID',
							'NAME',
							'PRESET_NAME' => 'PRESET.NAME',
							'RQ_COMPANY_NAME',
							'RQ_COMPANY_FULL_NAME',
							'RQ_NAME',
							'RQ_LAST_NAME',
							'RQ_FIRST_NAME',
							'RQ_SECOND_NAME',
						],
					])->fetchAll();
					if($requisites)
					{
						if(count($requisites) == 1)
						{
							$this->requisiteIds = (int)$requisites[0]['ID'];
						}
						else
						{
							$this->requisiteIds = [];
							foreach($requisites as $requisite)
							{
								$this->requisiteIds[$requisite['ID']] = [
									'VALUE' => $requisite['ID'],
									'TITLE' => $this->getRequisiteTitle($requisite),
									'SELECTED' => false,
								];
								if($requisiteId && $requisiteId == $requisite['ID'])
								{
									$this->requisiteIds[$requisite['ID']]['SELECTED'] = true;
								}
							}
						}
					}
				}
			}
		}

		return $this->requisiteIds;
	}

	private function getRequisiteTitle(array $requisite): string
	{
		$name = (string)$requisite['NAME'];
		if (
			!isset($requisite['PRESET_NAME'])
			|| trim($name) !== trim((string)$requisite['PRESET_NAME'])
		)
		{
			return $name;
		}

		foreach (['RQ_COMPANY_NAME', 'RQ_COMPANY_FULL_NAME', 'RQ_NAME'] as $fieldName)
		{
			$value = trim((string)($requisite[$fieldName] ?? ''));
			if ($value !== '')
			{
				return $value;
			}
		}

		$nameParts = [];
		foreach (['RQ_LAST_NAME', 'RQ_FIRST_NAME', 'RQ_SECOND_NAME'] as $fieldName)
		{
			$value = trim((string)($requisite[$fieldName] ?? ''));
			if ($value !== '')
			{
				$nameParts[] = $value;
			}
		}

		return $nameParts === [] ? $name : implode(' ', $nameParts);
	}

	/**
	 * @return int
	 */
	public function getBankDetailId()
	{
		if ($this->bankDetailIds === null && $this->isLoaded())
		{
			$bankDetailId = null;

			if (isset($this->data['BANK_DETAIL']) && $this->data['BANK_DETAIL'] instanceof DataProvider)
			{
				$bankDetail = $this->data['BANK_DETAIL'];

				/** @var DataProvider $bankDetail */
				$bankDetailId = $bankDetail->getSource();
			}
			elseif (!empty($this->getOptions()['VALUES']['BANK_DETAIL']))
			{
				$bankDetailId = DataProviderManager::getInstance()->getValueFromList(
					$this->getOptions()['VALUES']['BANK_DETAIL'],
					true
				);
			}
			else
			{
				$linkData = $this->getLinkData();
				if (is_array($linkData))
				{
					$bankDetailId = $linkData['BANK_DETAIL_ID'] ?? null;
				}
			}

			$requisiteId = DataProviderManager::getInstance()
				->getValueFromList($this->getRequisiteId(), true)
			;
			if (!is_array($requisiteId) && $requisiteId > 0)
			{
				$bankDetails = EntityBankDetail::getSingleInstance()?->getList([
					'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
					'filter' => [
						'=ENTITY_TYPE_ID' => \CCrmOwnerType::Requisite,
						'=ENTITY_ID' => $requisiteId
					],
					'select' => ['ID', 'NAME'],
				])->fetchAll();
				if ($bankDetails)
				{
					if (count($bankDetails) === 1)
					{
						$this->bankDetailIds = (int)$bankDetails[0]['ID'];
					}
					else
					{
						$this->bankDetailIds = [];

						foreach ($bankDetails as $bankDetail)
						{
							$this->bankDetailIds[$bankDetail['ID']] = [
								'VALUE' => $bankDetail['ID'],
								'TITLE' => $bankDetail['NAME'],
								'SELECTED' => false,
							];
							if ($bankDetailId && $bankDetailId == $bankDetail['ID'])
							{
								$this->bankDetailIds[$bankDetail['ID']]['SELECTED'] = true;
							}
						}
					}
				}
			}
		}

		return $this->bankDetailIds;
	}

	public function getPaymentQrCode(): ?string
	{
		// The code carries the requisites of the own company: none to a user it is closed to.
		if ($this->isClosedToTheUserOfValues('MY_COMPANY'))
		{
			return null;
		}
		if (!is_null($this->paymentQrCodePath))
		{
			return $this->paymentQrCodePath;
		}

		if (!$this->isLoaded())
		{
			return null;
		}

		$transactionData = $this->prepareTransactionData();

		// set additional transaction data:
		// - Purpose
		$transactionData->setPurpose($this->getPurposeValue());
		$paymentQr = new Barcode\Payment($transactionData);
		if (!$paymentQr->validate()->isSuccess())
		{
			return null;
		}

		$this->paymentQrCodePath = $paymentQr->saveToTemporaryFile();

		return $this->paymentQrCodePath;
	}

	public function getMyCompanyProvider(): ?Company
	{
		// The value is calculated here past getValue(): the cut of the user of the values is asked by itself.
		if ($this->isClosedToTheUserOfValues('MY_COMPANY'))
		{
			return null;
		}
		$dataProviderManager = DataProviderManager::getInstance();
		$myCompany = $dataProviderManager->getDataProviderValue($this, 'MY_COMPANY');
		if (!($myCompany instanceof Company))
		{
			if (is_array($myCompany))
			{
				// several my companies, get selected one
				$myCompany = $dataProviderManager->getValueFromList($myCompany);
			}

			// we have id of my company
			if (is_numeric($myCompany))
			{
				$myCompanyFieldDescription = $this->fields['MY_COMPANY'] ?? null;
				if (is_array($myCompanyFieldDescription))
				{
					$myCompany = $dataProviderManager->createDataProvider($myCompanyFieldDescription, $myCompany, $this);
				}
			}
		}

		return $myCompany instanceof Company ? $myCompany : null;
	}

	public function prepareTransactionData(): TransactionData
	{
		[$myCompanyRequisites, $myCompanyBankDetail] = $this->getMyCompanyRequisitesAndBankDetail();
		$myCompanyTransactionPartyData = DataAssembler::createTransactionPartyDataByRequisiteData(
			$myCompanyRequisites,
			$myCompanyBankDetail
		);
		[$requisites, $bankDetails] = $this->extractRequisiteAndBankDetailDataFromProvider($this);
		$clientTransactionPartyData = DataAssembler::createTransactionPartyDataByRequisiteData(
			$requisites,
			$bankDetails
		);

		return new TransactionData($myCompanyTransactionPartyData, $clientTransactionPartyData);
	}

	/**
	 * @internal May be refactored soon. Do not use it in your code. Is not covered by backwards compatibility
	 *
	 * @return array[] = [
	 *     $requisites,
	 *     $bankDetail
	 * ];
	 */
	final public function getMyCompanyRequisitesAndBankDetail(): array
	{
		$myCompanyRequisites = [];
		$myCompanyBankDetail = [];

		$myCompany = $this->getMyCompanyProvider();
		if ($myCompany)
		{
			[$myCompanyRequisites, $myCompanyBankDetail] = $this->extractRequisiteAndBankDetailDataFromProvider($myCompany, 'MY_COMPANY');
		}

		return [
			$myCompanyRequisites,
			$myCompanyBankDetail,
		];
	}

	/**
	 * @internal May be refactored soon. Do not use it in your code.
	 * Is not covered by backwards compatibility
	 *
	 * @return array[] = [
	 *     $requisites,
	 *     $bankDetail
	 * ];
	 */
	final public function getClientRequisitesAndBankDetail(): array
	{
		return $this->extractRequisiteAndBankDetailDataFromProvider($this);
	}

	protected function extractRequisiteAndBankDetailDataFromProvider(
		CrmEntityDataProvider $provider,
		string $prefix = ''
	): array
	{
		$requisiteData = [];
		$bankDetailData = [];
		$optionValues = $this->getOptions()['VALUES'] ?? [];
		$dataProviderManager = DataProviderManager::getInstance();
		$requisiteId = $dataProviderManager->getDataProviderValue($provider, 'REQUISITE');
		if (is_array($requisiteId))
		{
			$requisiteId = $dataProviderManager->getValueFromList($requisiteId);
		}
		if (!is_scalar($requisiteId) || (int)$requisiteId <= 0)
		{
			$requisiteId = null;
		}
		$requisite = null;
		$requisiteFieldDescription = $provider->getFields()['REQUISITE'] ?? null;
		if (is_array($requisiteFieldDescription))
		{
			$requisite = $dataProviderManager->createDataProvider(
				$requisiteFieldDescription,
				$requisiteId,
				$provider
			);
		}
		if ($requisite)
		{
			$requisiteData = $dataProviderManager->getArray($requisite, [
				'rawValue' => true,
			]);
		}
		else
		{
			$requisite = new Requisite(0);
		}
		foreach ($requisite->getFields() as $placeholder => $fieldDescription)
		{
			$templatePlaceholder = $dataProviderManager->valueToPlaceholder(
				($prefix ? $prefix . '.' : '')
				. 'REQUISITE'
				. '.' . $placeholder
			);
			if (isset($optionValues[$templatePlaceholder]))
			{
				$requisiteData[$placeholder] = $optionValues[$templatePlaceholder];
				continue;
			}
			if (($fieldDescription['TYPE'] ?? '') === static::FIELD_TYPE_NAME)
			{
				$requisiteData[$placeholder] = $requisite->getRawNameValue($placeholder);
			}
		}

		$bankDetailId = $dataProviderManager->getDataProviderValue($provider, 'BANK_DETAIL');
		if (is_array($bankDetailId))
		{
			$bankDetailId = $dataProviderManager->getValueFromList($bankDetailId);
		}
		if (!is_scalar($bankDetailId) || (int)$bankDetailId <= 0)
		{
			$bankDetailId = null;
		}
		$bankDetail = null;
		$bankDetailFieldDescription = $provider->getFields()['BANK_DETAIL'] ?? null;
		if (is_array($bankDetailFieldDescription))
		{
			$bankDetail = $dataProviderManager->createDataProvider(
				$provider->getFields()['BANK_DETAIL'],
				$bankDetailId,
				$provider
			);
		}
		if ($bankDetail)
		{
			$bankDetailData = $dataProviderManager->getArray($bankDetail, [
				'rawValue' => true,
			]);
		}
		else
		{
			$bankDetail = new BankDetail(0);
		}
		foreach ($bankDetail->getFields() as $placeholder => $fieldDescription)
		{
			$templatePlaceholder = $dataProviderManager->valueToPlaceholder(
				($prefix ? $prefix . '.' : '')
				. 'BANK_DETAIL'
				. '.' . $placeholder
			);
			if (isset($optionValues[$templatePlaceholder]))
			{
				$bankDetailData[$placeholder] = $optionValues[$templatePlaceholder];
			}
		}

		return [
			$requisiteData,
			$bankDetailData,
		];
	}

	/**
	 * @param null $defaultMyCompanyId
	 * @return int|array
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public function getMyCompanyId($defaultMyCompanyId = null)
	{
		$defaultMyCompanyId = intval($defaultMyCompanyId);
		if(!$defaultMyCompanyId)
		{
			$defaultMyCompanyId = $this->getLinkData()['MYCOMPANY_ID'] ?? null;
		}
		if(!$defaultMyCompanyId)
		{
			$defaultMyCompanyId = EntityLink::getDefaultMyCompanyId();
		}

		$companies = [];
		$res = \CCrmCompany::GetListEx(
			['ID' => 'ASC'],
			['IS_MY_COMPANY' => 'Y', 'CHECK_PERMISSIONS' => 'N'],
			false,
			false,
			['ID', 'TITLE']
		);
		while($company = $res->Fetch())
		{
			$selected = false;
			if($defaultMyCompanyId > 0 && $defaultMyCompanyId == $company['ID'])
			{
				$selected = true;
			}
			$companies[] = [
				'VALUE' => $company['ID'],
				'TITLE' => $company['TITLE'],
				'SELECTED' => $selected,
			];
		}
		if(count($companies) === 0)
		{
			return null;
		}
		elseif(count($companies) === 1)
		{
			return $companies[0]['VALUE'];
		}

		return $companies;
	}

	/**
	 * @return int|null
	 */
	public function getCompanyId()
	{
		if(isset($this->data['COMPANY_ID']) && $this->data['COMPANY_ID'] > 0)
		{
			return $this->data['COMPANY_ID'];
		}

		return null;
	}

	/**
	 * @return int|null
	 */
	public function getContactId()
	{
		if(isset($this->data['CONTACT_ID']) && $this->data['CONTACT_ID'] > 0)
		{
			return $this->data['CONTACT_ID'];
		}

		return null;
	}

	/**
	 * @return array
	 */
	protected function loadMultiFields()
	{
		$result = [];
		if($this->isLoaded())
		{
			if($this->multiFields === null)
			{
				$this->multiFields = [];

				$entityId = \CCrmOwnerType::CompanyName;
				$elementId = $this->getCompanyId();
				if(!$elementId)
				{
					$elementId = $this->getContactId();
					$entityId = \CCrmOwnerType::ContactName;
				}

				if($elementId > 0)
				{
					$multiFieldDbResult = \CCrmFieldMulti::GetList(
						['ID' => 'asc'],
						[
							'ENTITY_ID' => $entityId,
							'ELEMENT_ID' => $elementId,
						]
					);
					while($multiField = $multiFieldDbResult->Fetch())
					{
						$this->multiFields[$multiField['TYPE_ID']][] = $multiField;
					}
					$this->multiFields = $this->multiFieldsOfReader($this->multiFields, $entityId, $elementId);
				}
			}
			$result = $this->multiFields;
		}

		return $result;
	}

	/**
	 * @param string $type - EMAIL, PHONE, WEB, IM.
	 * @param string $valueType - HOME, WORK, OTHER.
	 * @return array
	 */
	protected function getMultiFields($type = null, $valueType = null)
	{
		$multiFields = $this->loadMultiFields();

		$result = [];
		foreach($multiFields as $typeId => $fields)
		{
			if(!empty($type) && $typeId == $type || (empty($type)))
			{
				if(is_array($fields))
				{
					foreach($fields as $value)
					{
						if(
							(!empty($valueType) && $value['VALUE_TYPE'] == $valueType)
							|| (empty($valueType))
						)
						{
							$result[] = $value['VALUE'];
						}
					}
				}
			}
		}

		return $result;
	}

	/**
	 * @return array
	 */
	public function getClientPhone()
	{
		return $this->getMultiFields('PHONE');
	}

	/**
	 * @return array
	 */
	public function getClientEmail()
	{
		return $this->getMultiFields('EMAIL');
	}

	/**
	 * @return array
	 */
	public function getClientWeb()
	{
		return $this->getMultiFields('WEB');
	}

	/**
	 * @return string
	 */
	public function getClientName()
	{
		$result = $this->getClientNameFromRequisites();
		if ($result)
		{
			return $result;
		}

		$result = $this->getClientNameFromCompany();
		if ($result)
		{
			return $result;
		}

		return $this->getClientNameFromContact();
	}

	/**
	 * @return string
	 */
	private function getClientNameFromRequisites(): string
	{
		$result = '';

		$requisiteIds = $this->getRequisiteId();
		$requisiteId = (int)(is_array($requisiteIds) ? key($requisiteIds) : $requisiteIds);
		if ($requisiteId)
		{
			$requisite = EntityRequisite::getSingleInstance()->getList([
				'filter' => ['=ID' => $requisiteId]
			])->fetch();

			if ($requisite)
			{
				if (!empty($requisite['RQ_COMPANY_NAME']))
				{
					$result = $requisite['RQ_COMPANY_NAME'];
				}
				else
				{
					if (!empty($requisite['RQ_FIRST_NAME']) && !empty($requisite['RQ_LAST_NAME']))
					{
						$result = \CCrmContact::PrepareFormattedName(
							[
								'NAME' => $requisite['RQ_FIRST_NAME'],
								'LAST_NAME' => $requisite['RQ_LAST_NAME'],
								'SECOND_NAME' => $requisite['RQ_SECOND_NAME'],
							],
							static::getNameFormat()
						);
					}
				}
			}
		}

		return (string)$result;
	}

	/**
	 * @return string
	 */
	private function getClientNameFromCompany(): string
	{
		$result = '';

		$companyId = (int)$this->getCompanyId();
		if ($companyId)
		{
			$company = CompanyTable::getById($companyId)->fetch();
			if ($company)
			{
				$result = $company['TITLE'] ?? null;
			}
		}

		return (string)$result;
	}

	/**
	 * @return string
	 */
	private function getClientNameFromContact(): string
	{
		$result = '';

		$contactId = (int)$this->getContactId();
		if ($contactId)
		{
			$contact = ContactTable::getById($contactId)->fetch();
			if ($contact && !empty($contact['NAME']) && !empty($contact['LAST_NAME']))
			{
				$result = \CCrmContact::PrepareFormattedName(
					[
						'NAME' => $contact['NAME'],
						'LAST_NAME' => $contact['LAST_NAME'],
						'SECOND_NAME' => $contact['SECOND_NAME'],
					],
					static::getNameFormat()
				);
			}
		}

		return (string)$result;
	}

	/**
	 * @return array
	 */
	public function getClientIm()
	{
		$multiFields = $this->loadMultiFields();
		$descriptions = \CCrmFieldMulti::GetEntityTypes()['IM'];

		$result = [];
		foreach($multiFields as $typeId => $fields)
		{
			if($typeId == 'IM')
			{
				if(is_array($fields))
				{
					foreach($fields as $value)
					{
						$result[] = $descriptions[$value['VALUE_TYPE']]['SHORT'].': '.$value['VALUE'];
					}
				}
			}
		}

		return $result;
	}

	/**
	 * @return int|string
	 */
	public function getAssignedId()
	{
		return $this->data['ASSIGNED_BY_ID'];
	}

	/**
	 * @param Document $document
	 * @return array
	 */
	public function getAdditionalDocumentInfo(Document $document)
	{
		// The answer goes to the user of the document, past its context: the own company closed to him is told by
		// nothing in it (its QR code, its link). A document with no check of the access is answered as before.
		$readerId = $document->getIsCheckAccess() ? (int)$document->getUserId() : 0;

		return $readerId > 0
			? self::forReader($readerId, fn(): array => $this->additionalDocumentInfoOf($document))
			: $this->additionalDocumentInfoOf($document)
		;
	}

	private function additionalDocumentInfoOf(Document $document): array
	{
		$data = parent::getAdditionalDocumentInfo($document);

		$stampPlaceholders = [];
		$data['changeStampsEnabled'] = false;
		$template = $document->getTemplate();
		if ($template)
		{
			$stampPlaceholders = $this->getTemplateStampsFields($template);
		}
		if (empty($stampPlaceholders))
		{
			$data['changeStampsDisabledReason'] = GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_STAMPS_DISABLED_NO_TEMPLATE_V2');
		}
		else
		{
			$documentStampFields = $this->getDocumentFieldsValues($document, $stampPlaceholders);
			foreach ($stampPlaceholders as $placeholder)
			{
				if (
					!empty($documentStampFields[$placeholder])
					&& $documentStampFields[$placeholder] != false
				)
				{
					$data['changeStampsEnabled'] = true;
					break;
				}
			}
		}
		$templateFields = $template?->getFields() ?? [];
		$qrPlaceholder = 'PaymentQrCode';
		$data['changeQrCodeEnabled'] = false;
		$data['qrCodeEnabled'] = false;
		if (!isset($templateFields[$qrPlaceholder]))
		{
			$data['changeQrCodeDisabledReason'] = GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_PAYMENT_QR_CODE_DISABLED_NO_TEMPLATE');
		}
		else
		{
			if (empty($this->getPaymentQrCode()))
			{
				$data['changeQrCodeDisabledReason'] = GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_PAYMENT_QR_CODE_DISABLED_NO_DATA');
			}
			else
			{
				$documentQrCodeFields = $this->getDocumentFieldsValues($document, [$qrPlaceholder]);
				$data['changeQrCodeEnabled'] = true;
				$data['qrCodeEnabled'] = (
					!empty($documentQrCodeFields[$qrPlaceholder])
					&& $documentQrCodeFields[$qrPlaceholder] != false
				);
			}
		}
		if (!$data['changeStampsEnabled'] && !empty($stampPlaceholders))
		{
			$data['changeStampsDisabledReason'] = GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_STAMPS_DISABLED_EMPTY_FIELDS');
			$data['myCompanyEditUrl'] = $this->getMyCompanyEditUrl();
			if($data['myCompanyEditUrl'])
			{
				$data['changeStampsDisabledReason'] .= '<br />'.GetMessage('CRM_DOCGEN_CRMENTITYDATAPROVIDER_EDIT_MY_COMPANY', ['#URL#' => $data['myCompanyEditUrl']]);
			}
		}

		$products = [];

		$currencyId = $this->getRawValue('CURRENCY_ID');
		$products['currencyId'] = is_string($currencyId) ? $currencyId : null;

		$totalSum = $this->getRawValue('TOTAL_SUM');
		$products['totalSum'] = is_numeric($totalSum) ? $totalSum : null;

		$totalRows = $this->getRawValue('TOTAL_ROWS');
		$products['totalRows'] = is_numeric($totalRows) ? $totalRows : null;

		$productsWithNotNullValues = array_filter($products, fn($value) => !is_null($value));
		if (!empty($productsWithNotNullValues))
		{
			$data['products'] = $products;
		}

		return $data;
	}

	protected function getDocumentFieldsValues(Document $document, array $fieldsNames): array
	{
		$result = [];
		if (is_callable([$document, 'getValue']))
		{
			foreach ($fieldsNames as $fieldName)
			{
				$result[$fieldName] = $document->getValue($fieldName);
			}

			return $result;
		}

		$fieldsData = $document->getFields($fieldsNames);
		foreach ($fieldsNames as $fieldName)
		{
			$result[$fieldName] = $fieldsData[$fieldName]['VALUE'] ?? null;
		}

		return $result;
	}

	/**
	 * @param Template $template
	 * @return array
	 */
	protected function getTemplateStampsFields(Template $template)
	{
		$placeholders = [];

		$fields = $template->getFields();
		foreach($fields as $placeholder => $field)
		{
			if(isset($field['TYPE']) && $field['TYPE'] === DataProvider::FIELD_TYPE_STAMP)
			{
				$placeholders[] = $placeholder;
			}
		}

		return $placeholders;
	}

	/**
	 * @param bool $singleOnly
	 * @return bool|string
	 */
	public function getMyCompanyEditUrl($singleOnly = true)
	{
		if ($this->isClosedToTheUserOfValues('MY_COMPANY'))
		{
			return false;
		}
		$siteDir = rtrim(SITE_DIR, '/');
		if($singleOnly)
		{
			$myCompanyId = DataProviderManager::getInstance()->getValueFromList($this->getMyCompanyId());
			if($myCompanyId > 0)
			{
				return $siteDir.'/crm/configs/mycompany/edit/'.$myCompanyId.'/';
			}
			else
			{
				return false;
			}
		}
		else
		{
			$myCompanyId = $this->getMyCompanyId();
			if(is_array($myCompanyId))
			{
				return $siteDir.'/crm/configs/mycompany/';
			}
			elseif($myCompanyId > 0)
			{
				return $siteDir.'/crm/configs/mycompany/edit/'.$myCompanyId.'/';
			}
			else
			{
				return $siteDir.'/crm/company/details/0/?mycompany=y';
			}
		}
	}

	/**
	 * Get Primary Address (it used to be like this).
	 * If Primary Address is empty - get Delivery Address instead (as this is new by default address type).
	 *
	 * @return string
	 */
	public function getAddress()
	{
		$address = $this->getAddressFromRequisite($this->fields['REQUISITE'], 'PRIMARY_ADDRESS');
		if(empty($address))
		{
			$address = $this->getAddressFromRequisite($this->fields['REQUISITE'], 'DELIVERY_ADDRESS');
		}

		return $address;
	}

	/**
	 * @return string
	 */
	public function getPrimaryAddress()
	{
		return $this->getAddressFromRequisite($this->fields['REQUISITE'], 'PRIMARY_ADDRESS');
	}

	/**
	 * @return string
	 */
	public function getRegisteredAddress()
	{
		return $this->getAddressFromRequisite($this->fields['REQUISITE'], 'REGISTERED_ADDRESS');
	}

	/**
	 * @internal
	 * @param array $requisiteFieldDescription
	 * @param string $placeholder
	 * @return array
	 */
	protected function getAddressFromRequisite(array $requisiteFieldDescription, $placeholder)
	{
		$address = '';

		$data = $this->getComplexFieldData('REQUISITE', $requisiteFieldDescription, Requisite::class);

		if(
			isset($data[$placeholder])
			&& is_array($data[$placeholder])
		)
		{
			$address = $data[$placeholder];
		}

		return $address;
	}

	private function getComplexFieldData(string $fieldName, array $fieldDescription, string $dataProviderClass): array
	{
		if (!is_a($dataProviderClass, DataProvider::class, true))
		{
			return [];
		}

		$data = [];

		$value = $this->getValue($fieldName);
		if (!is_a($value, $dataProviderClass) && !empty($value))
		{
			$value = DataProviderManager::getInstance()->getValueFromList($value);
			$value = DataProviderManager::getInstance()->createDataProvider($fieldDescription, $value, $this, $fieldName);
		}

		if (is_a($value, $dataProviderClass))
		{
			$data = DataProviderManager::getInstance()->getArray($value);
		}

		return $data;
	}

	/**
	 * @return array
	 */
	protected function getHiddenFields()
	{
		return array_merge(parent::getHiddenFields(), [
			'UTS_OBJECT',
			'CONTACT_BINDINGS',
		]);
	}

	/**
	 * @return string
	 * @throws \Bitrix\Main\ObjectPropertyException
	 */
	public static function getNameFormat()
	{
		$formatId = PersonNameFormatter::getFormatID();
		if($formatId == PersonNameFormatter::Dflt)
		{
			return DataProviderManager::getInstance()->getCulture()->getNameFormat();
		}
		else
		{
			return PersonNameFormatter::getFormatByID($formatId);
		}
	}

	/**
	 * @return array
	 */
	public function getAnotherPhone()
	{
		return $this->getMultiFields('PHONE', 'OTHER');
	}

	/**
	 * @return array
	 */
	public function getAnotherEmail()
	{
		return $this->getMultiFields('EMAIL', 'OTHER');
	}

	/**
	 * @return array
	 */
	public function getHomeEmail()
	{
		return $this->getMultiFields('EMAIL', 'HOME');
	}

	/**
	 * @return array
	 */
	public function getWorkEmail()
	{
		return $this->getMultiFields('EMAIL', 'WORK');
	}

	/**
	 * @return array
	 */
	public function getMobilePhone()
	{
		return $this->getMultiFields('PHONE', 'MOBILE');
	}

	/**
	 * @return array
	 */
	public function getWorkPhone()
	{
		return $this->getMultiFields('PHONE', 'WORK');
	}

	/**
	 * @return array
	 */
	public function getHomePhone()
	{
		return $this->getMultiFields('PHONE', 'HOME');
	}

	/**
	 * @return string
	 */
	public function getLangPhrasesPath()
	{
		Loc::loadLanguageFile(__FILE__);

		return Path::getDirectory(Path::normalize(__FILE__)).'/../phrases';
	}

	/**
	 * @return bool
	 */
	protected function hasLeadField()
	{
		return false;
	}

	private function getPurposeValue(): ?string
	{
		if ($this->getParentProvider() !== null)
		{
			return null;
		}

		$options = $this->getOptions();
		if (isset($options['VALUES'][PaymentQrCodePurpose::FIELD_UID]))
		{
			return (string)($options['VALUES'][PaymentQrCodePurpose::FIELD_UID] ?? '');
		}

		$templateId = DataProviderManager::getInstance()->getContext()->getTemplateId();
		$identifier = $this->getTimelineItemIdentifier();

		return ($templateId > 0 && $identifier)
			? PaymentQrCodePurpose::getValue($templateId, $identifier)
			: null
		;
	}
}
