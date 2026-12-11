<?php

namespace Bitrix\Crm\Controller\Activity;

use Bitrix\Calendar\UserSettings;
use Bitrix\Crm\Activity\CalendarEventEditPermissionChecker;
use Bitrix\Crm\Activity\Entity;
use Bitrix\Crm\Activity\Provider;
use Bitrix\Crm\Activity\Provider\ToDo\Block\Calendar;
use Bitrix\Crm\Activity\Provider\ToDo\BlocksManager;
use Bitrix\Crm\Activity\ToDo\ColorSettings\ColorSettingsProvider;
use Bitrix\Crm\Activity\TodoCreateNotification;
use Bitrix\Crm\Activity\TodoPingSettingsProvider;
use Bitrix\Crm\Company;
use Bitrix\Crm\Contact;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Entity\MessageBuilder\ProcessToDoActivityResponsible;
use Bitrix\Crm\Integration\Disk\HiddenStorage;
use Bitrix\Crm\Integration\Im\ProcessEntity\ToDoResponsibleNotification;
use Bitrix\Crm\Item;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\MessageSender\Channel\Correspondents\ToRepository;
use Bitrix\Crm\Multifield\Type\Phone;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Intranet\Util;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\PhoneNumber\Parser;
use CCrmActivity;
use CCrmOwnerType;

class ToDo extends Base
{
	public function getCalendarConfigAction(ItemIdentifier $itemIdentifier, ?int $activityId = null): ?array
	{
		if (!Loader::includeModule('calendar'))
		{
			$this->addError(new Error(Loc::getMessage('CRM_ACTIVITY_TODO_CALENDAR_MODULE_NOT_INSTALLED')));

			return null;
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canReadItemIdentifier($itemIdentifier))
		{
			$this->setAccessDenied();

			return null;
		}

		$userId = $this->getCurrentUserId();
		$calendarOwnerId = null;
		$crmSectionId = null;

		if ($activityId)
		{
			$activity = CCrmActivity::GetByID($activityId);
			if (!$activity)
			{
				$this->addError(ErrorCode::getNotFoundError());

				return null;
			}

			$authorId = $activity['AUTHOR_ID'];
			$readOnly = $userId !== (int)$authorId;
			$availableSections = \Bitrix\Crm\Integration\Calendar::getSectionListAvailableForUser($authorId);

			$calendarOwnerId = $authorId;

			$calendarEventId = (int)($activity['CALENDAR_EVENT_ID'] ?? 0);
			if ($readOnly && $calendarEventId > 0)
			{
				$meetingEvents = \Bitrix\Crm\Integration\Calendar::getChildMeetingEvents($calendarEventId, $userId, ['SECTION_ID']);
				if (!empty($meetingEvents))
				{
					$crmSectionId = (int)$meetingEvents[0]['SECTION_ID'];
				}
			}
		}
		else
		{
			$readOnly = false;
			$availableSections = \Bitrix\Crm\Integration\Calendar::getSectionListAvailableForUser($userId);

			$calendarOwnerId = $userId;
		}

		if ($crmSectionId === null)
		{
			$crmSectionId = \Bitrix\Crm\Integration\Calendar::getCrmSectionId($userId);
		}

		$hasDefaultSection = false;
		if (!empty($availableSections) && $crmSectionId > 0)
		{
			foreach ($availableSections as $section)
			{
				if ((int)$section['ID'] === $crmSectionId)
				{
					$hasDefaultSection = true;

					break;
				}
			}
		}

		if (!$hasDefaultSection)
		{
			$defaultUserCalendar = \Bitrix\Crm\Integration\Calendar::createDefault([
				'type' => 'user',
				'ownerId' => $calendarOwnerId,
			]);

			if ($defaultUserCalendar)
			{
				$availableSections[] = $defaultUserCalendar;
				$crmSectionId = $defaultUserCalendar['ID'];
			}
		}

		$trackingUsersList = UserSettings::getTrackingUsers($userId);

		$sections = [];
		foreach ($availableSections as $section)
		{
			if (!$readOnly && $section['PERM']['add'] === false && $section['PERM']['edit'] === false)
			{
				continue;
			}

			$sections[] = [
				'ID' => (int)$section['ID'],
				'NAME' => $section['NAME'],
				'COLOR' => $section['COLOR'],
				'OWNER_ID' => (int)$section['OWNER_ID'],
				'CAL_TYPE' => $section['CAL_TYPE'],
				'PERM' => $section['PERM'],
				'DEFAULT' => (int)$section['ID'] === $crmSectionId,
			];
		}

		$userSettings = \Bitrix\Calendar\UserSettings::get(Container::getInstance()->getContext()->getUserId());

		return [
			'sections' => $sections,
			'trackingUsersList' => $trackingUsersList,
			'readOnly' => $readOnly,
			'userSettings' => $userSettings,
		];
	}

	public function bindClientAction(Factory $factory, Item $entity, int $clientId, int $clientTypeId): ?array
	{
		$clientIdentifier = new ItemIdentifier($clientTypeId, $clientId);
		if (ToRepository::isClosedRecipient(ItemIdentifier::createByItem($entity), $clientTypeId, $clientId))
		{
			$this->setAccessDenied();

			return null;
		}

		$clientBinder = Container::getInstance()->getClientBinder();
		$result = $clientBinder->bind($factory, $entity, $clientIdentifier);

		if ($result->isSuccess())
		{
			return $this->getClientConfigAction($entity);
		}

		$this->addErrors($result->getErrors());

		return null;
	}

	// @todo refactor this
	public function getClientConfigAction(Item $entity): ?array
	{
		if (!Container::getInstance()->getUserPermissions()->item()->canReadItem($entity))
		{
			$this->addError(new Error(Loc::getMessage('CRM_ACCESS_DENIED')));

			return null;
		}

		$clients = [];

		// A client the reader may not see in the record is no one he plans a call to from it.
		$closedTypeIds = ToRepository::closedClientTypeIds(ItemIdentifier::createByItem($entity));
		if (!isset($closedTypeIds[\CCrmOwnerType::Contact]))
		{
			$this->addContacts($clients, $entity);
		}
		if (!isset($closedTypeIds[\CCrmOwnerType::Company]))
		{
			$this->addCompanies($clients, $entity);
			$this->addCompany($clients, $entity);
		}

		return [
			'clients' => $clients,
		];
	}

	private function addContacts(array &$clients, Item $entity): void
	{
		if (!$entity->hasField(Item::FIELD_NAME_CONTACT_BINDINGS))
		{
			return;
		}

		$contacts = $entity->getContacts();
		foreach ($contacts as $contact)
		{
			$clientEntityTypeId = \CCrmOwnerType::Contact;
			$clientEntityId = $contact->getId();
			$canReadClient = Container::getInstance()->getUserPermissions()->item()->canRead($clientEntityTypeId, $clientEntityId);

			if (!$canReadClient)
			{
				continue;
			}

			$this->appendClientPhones($clients, \CCrmOwnerType::Contact, $contact);
		}
	}

	private function addCompanies(array &$clients, Item $entity): void
	{
		if (
			$entity->getEntityTypeId() !== \CCrmOwnerType::Contact
			|| !$entity->hasField(Item\Contact::FIELD_NAME_COMPANY_BINDINGS)
		)
		{
			return;
		}

		/** @var Item\Contact $entity */
		$companies = $entity->getCompanies();
		foreach ($companies as $company)
		{
			$clientEntityTypeId = \CCrmOwnerType::Company;
			$clientEntityId = $company->getId();
			$canReadClient = Container::getInstance()->getUserPermissions()->item()->canRead($clientEntityTypeId, $clientEntityId);

			if (!$canReadClient)
			{
				continue;
			}

			$this->appendClientPhones($clients, \CCrmOwnerType::Company, $company);
		}
	}

	private function addCompany(&$clients, Item $entity): void
	{
		if (!$entity->hasField(Item::FIELD_NAME_COMPANY))
		{
			return;
		}

		$companyId = $entity->getCompanyId();
		if ($companyId)
		{
			$clientEntityTypeId = \CCrmOwnerType::Company;
			$clientEntityId = $companyId;
			$canReadCompany = Container::getInstance()
				->getUserPermissions()
				->item()
				->canRead($clientEntityTypeId, $clientEntityId)
			;

			if ($canReadCompany)
			{
				$clientTypeName = \CCrmOwnerType::ResolveName($clientEntityTypeId);

				$company = (new \Bitrix\Crm\Service\Broker\Company)->getById($companyId);
				if ($company)
				{
					$this->appendClientPhones($clients, \CCrmOwnerType::Company, $company);
				}
			}
		}
	}

	private function appendClientPhones(
		array &$clients,
		int $entityTypeId,
		Contact | Company $client
	): void
	{
		$clientId = $client->getId();
		$clientTypeName = \CCrmOwnerType::ResolveName($entityTypeId);
		$clientInfo = \CCrmEntitySelectorHelper::PrepareEntityInfo($clientTypeName, $clientId);

		$communication = [
			'customData' => [
				'entityId' => $clientId,
				'entityTypeId' => $entityTypeId,
			],
			'id' => $entityTypeId . '-' . $clientId,
			'title' => $client->getHeading(),
		];

		if (isset($clientInfo['ADVANCED_INFO']['MULTI_FIELDS']))
		{
			$phones = [];
			foreach ($clientInfo['ADVANCED_INFO']['MULTI_FIELDS'] as $mf)
			{
				if ($mf['TYPE_ID'] !== Phone::ID)
				{
					continue;
				}

				$phones[] = Parser::getInstance()->parse($mf['VALUE'])->format();
			}

			$communication['subtitle'] = implode(', ', $phones);
		}

		$clients[] = $communication;
	}

	public function getNearestAction(int $ownerTypeId, int $ownerId): ?array
	{
		$itemIdentifier = new ItemIdentifier($ownerTypeId, $ownerId);

		$todo = (new Entity\ToDo($itemIdentifier, new Provider\ToDo\ToDo()))->loadNearest();
		if (!$todo)
		{
			return null;
		}

		return [
			'id' => $todo->getId(),
			'parentActivityId' => $todo->getParentActivityId(),
			'description' => $todo->getDescription(),
			'deadline' => $todo->getDeadline()->toString(),
			'storageElementIds' => array_map(
				'intval',
				(new HiddenStorage())->fetchFileIdsByStorageFileIds($todo->getStorageElementIds())
			),
		];
   }

	public function addAction(
		int $ownerTypeId,
		int $ownerId,
		string $deadline,
		string $title = '',
		string $description = '',
		?int $responsibleId = null,
		?int $parentActivityId = null,
		array $fileTokens = [],
		array $settings = [],
		array $pingOffsets = [],
		?string $colorId = null,
		bool $isCopy = false,
	): ?array
	{
		$identifier = ItemIdentifier::createFromArray([
			'ENTITY_TYPE_ID' => $ownerTypeId,
			'ENTITY_ID' => $ownerId,
		]);
		if (!$identifier)
		{
			$this->addError(ErrorCode::getNotFoundError());
			return null;
		}

		$todo = new Entity\ToDo($identifier, new Provider\ToDo\ToDo());

		$todo = $this->getPreparedEntity(
			$todo,
			$title,
			$description,
			$deadline,
			$parentActivityId,
			$responsibleId,
			$pingOffsets,
			$colorId,
			$isCopy,
		);
		if (!$todo)
		{
			return null;
		}

		$todo->setAuthorId(Container::getInstance()->getContext()->getUserId() ?? $responsibleId);

		$blocksManager = BlocksManager::createFromEntity($todo);
		$saveConfig = $blocksManager->preEnrichEntity($settings);
		$options = $blocksManager->getEntityOptions($settings);

		if ($saveConfig->isNeedSave())
		{
			$result = $this->saveTodo($todo, $options);
			if ($result === null)
			{
				return null;
			}
		}

		$todo = $blocksManager->enrichEntityWithBlocks($settings, false, false);

		if (!empty($fileTokens))
		{
			// if success save - add files
			$storageElementIds = $this->saveFilesToStorage($ownerTypeId, $ownerId, $fileTokens);
			if (!empty($storageElementIds))
			{
				$todo->setStorageElementIds($storageElementIds);
			}
		}

		$result = $this->saveTodo($todo, $options);
		if ($result === null)
		{
			return null;
		}
		if (!$this->commitDeferredActions($blocksManager, $options))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();
		if (isset($responsibleId) && $responsibleId !== $currentUserId)
		{
			$this->notifyResponsibleAboutAdd($todo);
		}

		return $result;
	}

	public function updateAction(
		int $ownerTypeId,
		int $ownerId,
		string $deadline,
		int $id = null,
		string $title = '',
		string $description = '',
		?int $responsibleId = null,
		?int $parentActivityId = null,
		array $fileTokens = [],
		array $settings = [],
		array $pingOffsets = [],
		?string $colorId = null,
	): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		if ($todo->isCompleted())
		{
			$this->addError(new Error( Loc::getMessage('CRM_ACTIVITY_TODO_UPDATE_FILES_ERROR')));

			return null;
		}

		$prevResponsibleId = $todo->getResponsibleId();

		$todo = $this->getPreparedEntity(
			$todo,
			$this->titleTakenFromTheWriter($todo, $title),
			$description,
			$deadline,
			$parentActivityId,
			$responsibleId,
			$pingOffsets,
			$colorId,
		);
		if (!$todo)
		{
			return null;
		}

		if (!empty($fileTokens))
		{
			$currentStorageElementIds = $todo->getStorageElementIds() ?? [];
			$storageElementIds = $this->saveFilesToStorage(
				$ownerTypeId,
				$ownerId,
				$fileTokens,
				$id,
				$currentStorageElementIds
			);

			$todo->setStorageElementIds($storageElementIds);
		}

		$blocksManager = BlocksManager::createFromEntity($todo);
		$blocksManager->enrichEntityWithBlocks($settings);
		// The form showed no client closed to the user, so what it sends takes none of them away.
		$todo = $blocksManager->keepClientsClosedToTheUser();
		$options = $blocksManager->getEntityOptions($settings);

		$result = $this->saveTodo($todo, $options);
		if ($result === null)
		{
			return null;
		}
		if (!$this->commitDeferredActions($blocksManager, $options))
		{
			return null;
		}

		if (
			$prevResponsibleId !== null
			&& $responsibleId !== $prevResponsibleId
		)
		{
			$this->notifyResponsibleAboutUpdate($todo, $prevResponsibleId);
		}

		return $result;
	}

	protected function getPreparedEntity(
		Entity\ToDo $todo,
		string $title,
		string $description,
		string $deadline,
		?int $parentActivityId,
		?int $responsibleId = null,
		?array $pingOffsets = null,
		?string $colorId = null,
		bool $isCopy = false,
	): ?Entity\ToDo
	{
		$todo
			->setSubject($title)
			->setDescription($description)
		;

		$deadline = $this->prepareDatetime($deadline);
		if (!$deadline)
		{
			return null;
		}

		if (isset($parentActivityId) && !CCrmActivity::GetByID($parentActivityId))
		{
			$parentActivityId = null;
		}

		$todo
			->setDeadline($deadline)
			->setParentActivityId($parentActivityId)
		;

		if ($responsibleId)
		{
			if (!$this->isResponsibleUserAvailable($responsibleId))
			{
				$this->addError(new Error('The specified user cannot be assigned as responsible'));

				return null;
			}

			$todo->setResponsibleId($responsibleId);
		}

		if (isset($pingOffsets))
		{
			$pingOffsets = TodoPingSettingsProvider::filterOffsets($pingOffsets);
			$todo->appendAdditionalFields(['PING_OFFSETS' => $pingOffsets]);
		}

		if (isset($colorId))
		{
			$isAvailableColorId = (new ColorSettingsProvider())->isAvailableColorId($colorId);
			if ($isAvailableColorId)
			{
				$todo->setColorId($colorId);
			}
		}

		$todo->appendAdditionalFields(['IS_COPY' => $isCopy]);

		return $todo;
	}

	public function updateDeadlineAction(
		int $ownerTypeId,
		int $ownerId,
		int $id,
		string $value
	): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		$deadline = $this->prepareDatetime($value);
		if (!$deadline)
		{
			return null;
		}

		if ($todo->getCalendarEventId() > 0)
		{
			$blocksManager = (BlocksManager::createFromEntity($todo));
			$blocks = $blocksManager->fetchAsPlainArray();
			foreach ($blocks as &$block)
			{
				if ($block['id'] === Calendar::TYPE_NAME)
				{
					$block['from'] = $deadline->getTimestamp() * 1000;
					$block['to'] = $deadline->getTimestamp() * 1000 + $block['duration'];
				}
			}
			unset($block);

			$todo = $blocksManager->enrichEntityWithBlocks($blocks, true);
		}
		else
		{
			$todo->setDeadline($deadline);
		}

		return $this->saveTodo($todo, [], true);
	}

	public function updateDescriptionAction(
		int $ownerTypeId,
		int $ownerId,
		int $id,
		string $value
	): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		$todo->setDescription($value);

		$todo = (BlocksManager::createFromEntity($todo))->enrichEntityWithBlocks(null, true);

		return $this->saveTodo($todo, [], true);
	}

	public function updateFilesAction(
		int $ownerTypeId,
		int $ownerId,
		int $id,
		array $fileTokens = []
	): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		if ($todo->isCompleted())
		{
			$this->addError(new Error( Loc::getMessage('CRM_ACTIVITY_TODO_UPDATE_FILES_ERROR')));

			return null;
		}

		$todo->setStorageElementIds(
			$this->saveFilesToStorage(
				$ownerTypeId,
				$ownerId,
				$fileTokens,
				$id,
				$todo->getStorageElementIds() ?? []
			)
		);

		$todo = (BlocksManager::createFromEntity($todo))->enrichEntityWithBlocks(null, true);

		return $this->saveTodo($todo, [], true);
	}

	public function updateResponsibleUserAction(
		int $ownerTypeId,
		int $ownerId,
		int $id,
		int $responsibleId
	): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		if ($todo->isCompleted())
		{
			$this->addError(new Error( Loc::getMessage('CRM_ACTIVITY_TODO_UPDATE_RESPONSIBLE_USER_ERROR')));

			return null;
		}

		if ($responsibleId <= 0)
		{
			$this->addError(new Error('Parameter "responsibleId" must be greater than 0'));

			return null;
		}

		if (!$this->isResponsibleUserAvailable($responsibleId))
		{
			$this->addError(new Error('The specified user cannot be assigned as responsible'));

			return null;
		}

		$prevResponsibleId = $todo->getResponsibleId();
		$todo->setResponsibleId($responsibleId);

		if ($todo->getCalendarEventId() > 0)
		{
			$settings = $todo->getSettings();
			$users = $settings['USERS'] ?? [];
			if (!in_array((string)$responsibleId, $users, true))
			{
				$settings['USERS'][] = (string)$responsibleId;
				$todo->setSettings($settings);
			}

			$blocksManager = (BlocksManager::createFromEntity($todo));
			$blocks = $blocksManager->fetchAsPlainArray();
			foreach ($blocks as &$block)
			{
				if ($block['id'] === Calendar::TYPE_NAME)
				{
					$block['selectedUserIds'] = $settings['USERS'];
				}
			}
			unset($block);

			$todo = $blocksManager->enrichEntityWithBlocks($blocks, true);
		}

		$result = $this->saveTodo($todo, [], true);
		if ($result === null)
		{
			return null;
		}

		if ($prevResponsibleId !== null && $prevResponsibleId !== $responsibleId)
		{
			$this->notifyResponsibleAboutUpdate($todo, $prevResponsibleId);
		}

		return $result;
	}

	public function updateColorAction(int $ownerTypeId, int $ownerId, int $id, string $colorId): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);
		if (!$todo)
		{
			return null;
		}

		if ($todo->isCompleted())
		{
			$this->addError(new Error( Loc::getMessage('CRM_ACTIVITY_TODO_UPDATE_COLOR_ERROR')));

			return null;
		}

		if (!(new ColorSettingsProvider())->isAvailableColorId($colorId))
		{
			$this->addError(new Error( Loc::getMessage('CRM_ACTIVITY_TODO_WRONG_COLOR')));

			return null;
		}

		$todo->setColorId($colorId);

		$todo = (BlocksManager::createFromEntity($todo))->enrichEntityWithBlocks(null, true);

		return $this->saveTodo($todo, [], true);
	}

	private function isResponsibleUserAvailable(int $responsibleId): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return true;
		}

		return Util::isIntranetUser($responsibleId);
	}

	protected function loadEntity(int $ownerTypeId, int $ownerId, int $id): ?Entity\ToDo
	{
		$itemIdentifier = new ItemIdentifier($ownerTypeId, $ownerId);
		// A record the reader may not read is no owner he is told a to-do of: found or not, the answers apart would
		// name the hidden client of the record the to-do is of.
		$todo = $this->isOwnerToldToReader($itemIdentifier)
			? (new Entity\ToDo($itemIdentifier, new Provider\ToDo\ToDo()))->load($id)
			: null
		;

		if (!$todo)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		return $todo;
	}

	private function readerId(): int
	{
		return (int)Container::getInstance()->getContext()->getUserId();
	}

	/**
	 * The subject an update writes: the one the form gave in place of the stored subject - made of a client hidden
	 * from the writer - and sent back untouched is not taken, the stored one stays; a subject he typed is his.
	 */
	private function titleTakenFromTheWriter(Entity\ToDo $todo, string $title): string
	{
		$input = FormActivityConcealment::forHitReader($this->readerId())
			->withoutClosedInput(['SUBJECT' => $title], (int)$todo->getId())
		;

		return array_key_exists('SUBJECT', $input) ? $title : $todo->getSubject();
	}

	private function isOwnerToldToReader(ItemIdentifier $owner): bool
	{
		$readerId = $this->readerId();
		if (!FormActivityConcealment::forHitReader($readerId)->mayClose())
		{
			return true;
		}

		return Container::getInstance()->getUserPermissions()->item()->canRead(
			$owner->getEntityTypeId(),
			$owner->getEntityId(),
		);
	}

	public function skipEntityDetailsNotificationAction(int $entityTypeId, string $period): bool
	{
		if (!CCrmOwnerType::ResolveName($entityTypeId))
		{
			$this->addError(ErrorCode::getEntityTypeNotSupportedError($entityTypeId));
		}

		$result = (new TodoCreateNotification($entityTypeId))->skipForPeriod($period);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());
		}

		return $result->isSuccess();
	}

	private function saveTodo(Entity\ToDo $todo, array $options = [], bool $useCurrentSettings = false): ?array
	{
		$saveResult = $todo->save($options, $useCurrentSettings);
		if ($saveResult->isSuccess())
		{
			return [
				'id' => $todo->getId(),
			];
		}

		$this->addErrors($saveResult->getErrors());

		return null;
	}

	private function commitDeferredActions(BlocksManager $blocksManager, array $saveOptions = []): bool
	{
		$result = $blocksManager->commitDeferredActions($saveOptions);
		if ($result->isSuccess())
		{
			return true;
		}

		$this->addErrors($result->getErrors());

		return false;
	}

	private function saveFilesToStorage(
		int $ownerTypeId,
		int $ownerId,
		array $fileUploaderIds,
		?int $activityId = null,
		array $currentStorageElementIds = []
	): array
	{
		$fileUploader = new Provider\ToDo\FileUploader\Uploader(
			$fileUploaderIds,
			$ownerTypeId,
			$ownerId
		);

		$result = $fileUploader
			->setActivityId($activityId)
			->setCurrentStorageElementIds($currentStorageElementIds)
			->saveFilesToStorage()
		;

		if ($result->isSuccess())
		{
			return $result->getData()['ids'];
		}

		$this->addErrors($result->getErrors());

		return [];
	}

	public function fetchSettingsAction(int $ownerTypeId, int $ownerId, int $id): ?array
	{
		$todo = $this->loadEntity($ownerTypeId, $ownerId, $id);

		if (!$todo)
		{
			return null;
		}

		$itemIdentifier = new ItemIdentifier($ownerTypeId, $ownerId);
		$currentFileIds = $this->getCurrentFileIds($itemIdentifier, $todo->getStorageElementIds());

 		return [
			 'entityData' => [
				'id' => $todo->getId(),
				// The form is one more reading of the to-do: no subject made of a client hidden from the user.
				'title' => FormActivityConcealment::forHitReader($this->readerId())
					->subjectOf((int)$todo->getId(), $todo->getSubject()),
				'description' => $todo->getDescription(),
				'deadline' => $todo->getDeadline(),
				'currentFileIds' => array_values($currentFileIds),
				'colorId' => $todo->getSettings()['COLOR'] ?? null,
				'currentUser' => $this->getTodoCurrentUser($todo->getResponsibleId()),
				'pingOffsets' => $this->getPingOffsets($todo),
				'canChangeDeadline' => $this->canChangeDeadline($todo),
			 ],
			 'blocksData' => BlocksManager::createFromEntity($todo)->fetch(),
		];
	}

	private function canChangeDeadline(Entity\ToDo $todo): bool
	{
		$calendarEventId = (int)$todo->getCalendarEventId();
		if ($calendarEventId <= 0)
		{
			return true;
		}

		$userId = (int)(CurrentUser::get()->getId() ?? 0);

		return (new CalendarEventEditPermissionChecker())->canChangeDeadline($userId, $calendarEventId);
	}

	private function getPingOffsets(Entity\ToDo $todo): array
	{
		$offsets = (array)($todo->getSettings()['PING_OFFSETS'] ?? []);
		if (empty($offsets))
		{
			$offsets = Provider\ToDo\ToDo::getPingOffsets($todo->getId());
		}

		return $offsets;
	}

	public function getTodoCurrentUser(?int $userId): array
	{
		$currentUser = Container::getInstance()
			->getUserBroker()
			->getById($userId ?? CurrentUser::get()->getId());

		return [
			'userId' => $currentUser['ID'] ?? 0,
			'title' => $currentUser['FORMATTED_NAME'] ?? '',
			'detailUrl' => $currentUser['SHOW_URL'] ?? '',
			'imageUrl' => $currentUser['PHOTO_URL'] ?? '',
		];
	}

	// @todo remove/refactor after move files to block
	protected function getCurrentFileIds(ItemIdentifier $item, array $storageFileIds): array
	{
		return $this->getHiddenStorage($item)->fetchFileIdsByStorageFileIds(
			$storageFileIds,
			HiddenStorage::USE_DISK_OBJ_ID_AS_KEY
		);
	}

	// @todo remove/refactor after move files to block
	protected function getHiddenStorage(ItemIdentifier $item): HiddenStorage
	{
		return (new HiddenStorage())->setSecurityContextOptions([
			'entityTypeId' => $item->getEntityTypeId(),
			'entityId' => $item->getEntityId(),
		]);
	}

	private function notifyResponsibleAboutAdd(Entity\ToDo $todo): void
	{
		$currentUserId = $this->getCurrentUserId($todo);

		$this
			->getToDoResponsibleNotification($todo)
			->sendWhenAdd($todo->getResponsibleId(), $currentUserId)
		;
	}

	private function notifyResponsibleAboutUpdate(Entity\ToDo $todo, int $prevResponsibleId): void
	{
		$currentUserId = $this->getCurrentUserId($todo);

		$this
			->getToDoResponsibleNotification($todo)
			->sendWhenUpdate(
				$todo->getResponsibleId(),
				$prevResponsibleId,
				$currentUserId,
			)
		;
	}

	private function getToDoResponsibleNotification(Entity\ToDo $todo): ToDoResponsibleNotification
	{
		$entityTypeId = $todo->getOwner()->getEntityTypeId();
		$messageBuilder = new ProcessToDoActivityResponsible($entityTypeId);

		return new ToDoResponsibleNotification($todo, $messageBuilder);
	}

	private function getCurrentUserId(?Entity\ToDo $todo = null): ?int
	{
		$context = $todo?->getContext();
		$userId = $context?->getUserId();
		$scope = $context?->getScope();

		if ($userId)
		{
			return ($scope === Context::SCOPE_AUTOMATION ? null : $userId);
		}

		return $this->getCurrentUser()?->getId() ?? Container::getInstance()->getContext()->getUserId();
	}
}
