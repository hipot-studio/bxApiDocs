<?php

namespace Bitrix\Mail\Helper;

use Bitrix\HumanResources\Model\NodeMemberTable;
use Bitrix\HumanResources\Model\NodePathTable;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\Mail\Access\Permission\PermissionDictionary;
use Bitrix\Mail\Access\MailboxAccessController;
use Bitrix\Mail\Access\Permission\PermissionVariablesDictionary;
use Bitrix\Mail\Helper\Mailbox\MailboxConnectionRequestService;
use Bitrix\Mail\Helper\Entity\Department\DepartmentProvider;
use Bitrix\Mail\Helper\Entity\User\User;
use Bitrix\Mail\Helper\Mailbox\CrmImapFilter;
use Bitrix\Mail\Helper\Mailbox\MailboxSyncManager;
use Bitrix\Mail\Internals\MailEntityOptionsTable;
use Bitrix\Mail\Internals\Search\MailboxListSearchIndexTable;
use Bitrix\Mail\Integration\MailService\AdminMigrationProgressAccess;
use Bitrix\Mail\Integration\MailService\AdminMigrationProgressProvider;
use Bitrix\Mail\Internal\Service\SourceGeneration\ManualMigrationControl;
use Bitrix\Mail\Internal\Service\SourceGeneration\MigrationOperationSchema;
use Bitrix\Mail\Internal\Service\SourceGeneration\OperationTracker;
use Bitrix\Mail\Integration\MailService\MigrationStatus;
use Bitrix\Mail\Integration\MailService\MigrationStatusProvider;
use Bitrix\Mail\MailServicesTable;
use Bitrix\Main\Access\AccessCode;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Mail\Internals\MailboxAccessTable;
use Bitrix\Mail\MailboxTable;
use Bitrix\Mail\Helper\Entity\User\UserProvider;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Search\Content;
use Bitrix\Main\UserTable;
use Bitrix\Main\Type;
use Bitrix\Main\Mail\Internal;
use Bitrix\Main\Mail\Address;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Bitrix24\MailCounter;
use Bitrix\Main\ModuleManager;

class MailboxSettingsGridHelper
{
	protected const DEFAULT_PAGE_SIZE = 20;
	protected const DEFAULT_UNSEEN_LIMIT = 999;
	protected const USER_ENTITY = 'USER';
	protected const DEPARTMENT_ENTITY = 'DEPARTMENT';

	private UserProvider $userProvider;
	private DepartmentProvider $departmentProvider;
	private int $currentUserId;
	private MailboxAccessController $accessController;
	private MailboxConnectionRequestService $connectionRequestService;

	public function __construct()
	{
		$this->userProvider = new UserProvider();
		$this->departmentProvider = new DepartmentProvider();
		$this->currentUserId = (int)CurrentUser::get()->getId();
		$this->accessController = MailboxAccessController::getInstance($this->currentUserId);
		$this->connectionRequestService = new MailboxConnectionRequestService();
	}

	/**
	 * @return array<array{
	 *     ID: int,
	 *     ENTITIES_DATA: array,
	 *     OWNER_DATA: array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     },
	 *     EMAIL: string,
	 *     COUNTERS: array{
	 *         EMAIL: array{
	 *             value: int,
	 *             isOverLimit: bool
	 *         }
	 *     },
	 *     SENT_LIMITS_AND_COUNTERS: array{
	 *         daily_sent: int,
	 *         monthly_sent: int,
	 *         daily_limit: int|null,
	 *         monthly_limit: int|null
	 *     },
	 *     LAST_ACTIVITY: int|null,
	 *     MAILBOX_NAME: string,
	 *     CRM_ENABLED: 'Y'|'N',
	 *     CRM_FILTER_ACTIVE: bool,
	 *     HAS_ERROR: bool,
	 *     CRM_LEAD_RESP_DATA: array<array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     }>,
	 *     SENDER_NAME: string,
	 *     VOLUME_MB: string
	 * }>
	 */
	public function getGridData(int $limit, int $offset, array $filterData = []): array
	{
		if (!$this->currentUserId)
		{
			return [];
		}

		$rows = [];
		$showConnectionRequests = ($filterData['CONNECTION_REQUESTS'] ?? '') !== 'N';
		$totalRequestCount = $showConnectionRequests
			? $this->getMailboxConnectionRequestsTotalCount()
			: 0;

		if ($totalRequestCount > 0 && $offset < $totalRequestCount)
		{
			$connectionRequestRows = $this->getMailboxConnectionRequests($limit, $offset);
			$rows = array_merge($rows, $connectionRequestRows);
		}

		$remainingLimit = $limit - count($rows);
		if ($remainingLimit <= 0)
		{
			return $rows;
		}

		$mailboxOffset = max(0, $offset - $totalRequestCount);
		$hideProblemMailboxes = ($filterData['HIDE_PROBLEM_MAILBOXES'] ?? '') === 'Y';
		$allProblemIds = $this->getAllProblemMailboxIds();

		$mailboxes = [];

		if (!$hideProblemMailboxes && !empty($allProblemIds))
		{
			$totalProblemCount = $this->getFilteredProblemMailboxCount($allProblemIds, $filterData);

			if ($totalProblemCount > 0 && $mailboxOffset < $totalProblemCount)
			{
				$problemLimit = min($remainingLimit, $totalProblemCount - $mailboxOffset);
				$problemMailboxes = $this->getMailboxesWithOwners(
					$problemLimit,
					$mailboxOffset,
					$filterData,
					includeOnlyIds: $allProblemIds,
				);
				$this->setCanEditFlag($problemMailboxes);
				$mailboxes = array_merge($mailboxes, $problemMailboxes);

				$remainingLimit -= count($problemMailboxes);
			}

			$regularOffset = max(0, $mailboxOffset - $totalProblemCount);
		}
		else
		{
			$regularOffset = $mailboxOffset;
		}

		if ($remainingLimit > 0)
		{
			$excludeIds = !empty($allProblemIds) ? $allProblemIds : [];
			$regularMailboxes = $this->getMailboxesWithOwners(
				$remainingLimit,
				$regularOffset,
				$filterData,
				excludeIds: $excludeIds,
			);
			$this->setCanEditFlag($regularMailboxes);
			$mailboxes = array_merge($mailboxes, $regularMailboxes);
		}

		if (empty($mailboxes))
		{
			return $rows;
		}

		return array_merge($rows, $this->enrichAndPrepareMailboxRows($mailboxes));
	}

	/**
	 * @return array<array{
	 *     ID: int,
	 *     ENTITIES_DATA: array,
	 *     OWNER_DATA: array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     },
	 *     EMAIL: string,
	 *     COUNTERS: array{
	 *         EMAIL: array{
	 *             value: int,
	 *             isOverLimit: bool
	 *         }
	 *     },
	 *     SENT_LIMITS_AND_COUNTERS: array{
	 *         daily_sent: int,
	 *         monthly_sent: int,
	 *         daily_limit: int|null,
	 *         monthly_limit: int|null
	 *     },
	 *     LAST_ACTIVITY: int|null,
	 *     MAILBOX_NAME: string,
	 *     CRM_ENABLED: 'Y'|'N',
	 *     CRM_FILTER_ACTIVE: bool,
	 *     CRM_LEAD_RESP_DATA: array<array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     }>,
	 *     SENDER_NAME: string,
	 *     VOLUME_MB: string
	 * }>
	 */
	public function getGridDataWithOrmParams(array $ormParams, array $filterData = []): array
	{
		$limit = $ormParams['limit'] ?? self::DEFAULT_PAGE_SIZE;
		$offset = $ormParams['offset'] ?? 0;

		return $this->getGridData($limit, $offset, $filterData);
	}

	/**
	 * Streams native-filtered mailbox coordinates for the system-admin SMTP overview.
	 */
	public function iterateAdminMailboxCandidates(
		array $filterData,
		int $chunkSize = 100,
		?bool $problemOnly = null,
	): iterable
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new \Bitrix\Main\AccessDeniedException();
		}
		$chunkSize = max(1, min(100, $chunkSize));
		$ownerBuckets = Application::getConnection()->getType() === 'pgsql'
			? ['N', 'Y', null]
			: [null, 'N', 'Y'];
		foreach ($ownerBuckets as $ownerActive)
		{
			$lastId = 0;
			do
			{
				$query = $this->buildMailboxesWithOwnersQuery(true, false);
				$query->setSelect([
					'ID', 'ACTIVE', 'SERVER_TYPE', 'OWNER_ID' => 'USER_ID', 'OWNER_ACTIVE' => 'OWNER.ACTIVE', 'EMAIL',
				]);
				$this->applyFilterToQuery($query, $filterData);
				if ($ownerActive === null)
				{
					$query->whereNull('OWNER.ACTIVE');
				}
				else
				{
					$query->where('OWNER.ACTIVE', $ownerActive);
				}
				if ($problemOnly !== null || ($filterData['HIDE_PROBLEM_MAILBOXES'] ?? '') === 'Y')
				{
					$query->registerRuntimeField('ADMIN_PROBLEM_STATUS', [
						'data_type' => MailEntityOptionsTable::class,
						'reference' => [
							'=this.ID' => 'ref.MAILBOX_ID',
							'=ref.ENTITY_TYPE' => ['?', MailEntityOptionsTable::MAILBOX_TYPE_NAME],
							'=ref.PROPERTY_NAME' => ['?', MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME],
							'=ref.VALUE' => ['?', 'Y'],
						],
						'join_type' => 'LEFT',
					]);
					if ($problemOnly === true)
					{
						$query->whereNotNull('ADMIN_PROBLEM_STATUS.MAILBOX_ID');
					}
					else
					{
						$query->whereNull('ADMIN_PROBLEM_STATUS.MAILBOX_ID');
					}
				}
				if ($lastId > 0)
				{
					$query->where('ID', '<', $lastId);
				}
				$query->setOrder(['ID' => 'DESC']);
				$query->setLimit($chunkSize);
				$rows = $query->fetchAll();
				$seen = [];
				foreach ($rows as $row)
				{
					$lastId = (int)$row['ID'];
					if (isset($seen[$lastId]))
					{
						continue;
					}
					$seen[$lastId] = true;
					yield $row;
				}
			}
			while (count($rows) === $chunkSize);
		}
	}

	public function getAdminConnectionRequestCount(array $filterData): int
	{
		if (!CurrentUser::get()->isAdmin() || ($filterData['CONNECTION_REQUESTS'] ?? '') === 'N')
		{
			return 0;
		}

		return $this->getMailboxConnectionRequestsTotalCount();
	}

	public function getAdminConnectionRequestRows(int $limit, int $offset): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new \Bitrix\Main\AccessDeniedException();
		}

		return $this->getMailboxConnectionRequests($limit, $offset);
	}

	public function isAdminMailboxCandidate(int $mailboxId, array $filterData): bool
	{
		if (!CurrentUser::get()->isAdmin() || $mailboxId <= 0)
		{
			return false;
		}
		$query = $this->buildMailboxesWithOwnersQuery(true, false);
		$query->setSelect(['ID']);
		$query->where('ID', $mailboxId);
		$this->applyFilterToQuery($query, $filterData);
		if ($query->setLimit(1)->fetch() === false)
		{
			return false;
		}
		if (($filterData['HIDE_PROBLEM_MAILBOXES'] ?? '') !== 'Y')
		{
			return true;
		}

		return MailEntityOptionsTable::query()
			->setSelect(['MAILBOX_ID'])
			->where('MAILBOX_ID', $mailboxId)
			->where('ENTITY_TYPE', MailEntityOptionsTable::MAILBOX_TYPE_NAME)
			->where('PROPERTY_NAME', MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME)
			->where('VALUE', 'Y')
			->setLimit(1)
			->fetch() === false
		;
	}

	/**
	 * Enriches only mailbox IDs selected for the admin page.
	 */
	public function getAdminMailboxPageRows(array $mailboxIds): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			throw new \Bitrix\Main\AccessDeniedException();
		}
		if ($mailboxIds === [])
		{
			return [];
		}
		if (count($mailboxIds) > 100)
		{
			throw new \InvalidArgumentException('Too many mailbox IDs.');
		}
		$query = $this->buildMailboxesWithOwnersQuery(true, false);
		$query->whereIn('ID', $mailboxIds);
		$mailboxes = $query->fetchAll();
		$this->setCanEditFlag($mailboxes);

		return $this->enrichAndPrepareMailboxRows($mailboxes);
	}

	private function enrichAndPrepareMailboxRows(array $mailboxes): array
	{
		$mailboxIds = array_column($mailboxes, 'ID');
		$emails = array_column($mailboxes, 'EMAIL');
		$migrationStatuses = [];
		$adminMigrationStatuses = [];
		$adminProgressAccess = new AdminMigrationProgressAccess();
		$canReadAdminProgress = $adminProgressAccess->canRead($this->currentUserId);
		$canShowHiddenAdminProgress = $canReadAdminProgress && $adminProgressAccess->isEarlyDisplayEnabled();
		try
		{
			if ($mailboxIds !== [] && (new MigrationOperationSchema())->isReady())
			{
				$operations = (new OperationTracker())->findLatestForMailboxes($mailboxIds, [
					'MAILBOX_ID', 'OPERATION_ID', 'EXEC_STATE', 'STAGE', 'SWITCH_AUTHORIZED',
					'AUTO_RETRY', 'NEXT_RUN', 'LAST_ERROR_CODE', 'ERROR_OWNER',
				]);
				$statusProvider = new MigrationStatusProvider();
				$adminProgressProvider = new AdminMigrationProgressProvider();
				$manualWaiting = (new ManualMigrationControl())->findWaitingMailboxes($operations);
				foreach ($operations as $mailboxId => $operation)
				{
					$waitsForGrant = isset($manualWaiting[(int)$mailboxId]);
					$migrationStatuses[$mailboxId] = $statusProvider->fromRow($operation, $waitsForGrant);
					if (
						$canReadAdminProgress
						&& (
							$migrationStatuses[$mailboxId]?->visibility === 'active'
							|| $canShowHiddenAdminProgress
						)
					)
					{
						$adminMigrationStatuses[$mailboxId] = $adminProgressProvider->getListStatus(
							$operation,
							$waitsForGrant,
						);
					}
				}
			}
		}
		catch (\Throwable)
		{
			$migrationStatuses = [];
			$adminMigrationStatuses = [];
		}

		$emailLimitsAndCounters = $this->getEmailLimitsAndCounters($emails);

		$entityAccessData = $this->getEntityAccessData($mailboxIds);

		$allUserIds = array_column(($entityAccessData[self::USER_ENTITY] ?? []), 'ENTITY_ID');
		$allDepartmentAccessCodes = array_column(($entityAccessData[self::DEPARTMENT_ENTITY] ?? []), 'ACCESS_CODE');

		$ownerIds = [];
		foreach ($mailboxes as &$mailbox)
		{
			$mailbox['SENT_LIMITS_AND_COUNTERS'] = $emailLimitsAndCounters[$mailbox['EMAIL']];

			$options = $mailbox['OPTIONS'] ?? [];
			$crmLeadResp = $options['crm_lead_resp'] ?? [];
			$allUserIds = array_merge($allUserIds, $crmLeadResp);

			if ($mailbox['OWNER_ID'])
			{
				$allUserIds[] = $mailbox['OWNER_ID'];
				$ownerIds[] = $mailbox['OWNER_ID'];
			}
		}
		unset($mailbox);

		$errorMailboxIds = MailboxSyncManager::getMailboxesWithConnectionErrorForUsers(array_unique($ownerIds));
		$errorMailboxIdsMap = array_flip($errorMailboxIds);

		$crmFilterMap = CrmImapFilter::getConnectedMap($mailboxIds);

		$allUserIds = array_unique(array_filter($allUserIds));
		$users = $this->userProvider->getEntitiesInfo($allUserIds);

		$allDepartmentAccessCodes = array_unique(array_filter($allDepartmentAccessCodes));
		$departments = $this->departmentProvider->getEntitiesInfo($allDepartmentAccessCodes);

		$allEntitiesInfo = [];
		foreach (($entityAccessData[self::USER_ENTITY] ?? []) as $userAccessData)
		{
			$keyValue = (string)$userAccessData['ENTITY_ID'];
			$user = $users[$keyValue] ?? null;

			if ($user)
			{
				$allEntitiesInfo[$userAccessData['MAILBOX_ID']][] = $user;
			}
		}

		foreach (($entityAccessData[self::DEPARTMENT_ENTITY] ?? []) as $departmentAccessData)
		{
			$keyValue = str_replace('DR', 'D', $departmentAccessData['ACCESS_CODE']);
			$department = $departments[$keyValue] ?? null;

			if ($department)
			{
				$allEntitiesInfo[$departmentAccessData['MAILBOX_ID']][] = $department;
			}
		}

		$rows = [];
		foreach ($mailboxes as $mailbox)
		{
			$entitiesInfo = $allEntitiesInfo[$mailbox['ID']] ?? [];
			$dataFromOptions = $this->extractDataFromOptions($mailbox);
			$crmLeadRespIds = $dataFromOptions['crmLeadResp'];
			$crmLeadRespData = [];

			foreach ($crmLeadRespIds as $userId)
			{
				if (isset($users[$userId]))
				{
					$crmLeadRespData[] = $users[$userId];
				}
			}

			$ownerData = null;
			if ($mailbox['OWNER_ID'] && isset($users[$mailbox['OWNER_ID']]))
			{
				$ownerData = $users[$mailbox['OWNER_ID']];
			}

			$rows[] = $this->prepareGridRow(
				$mailbox,
				$entitiesInfo,
				$crmLeadRespData,
				$ownerData,
				$errorMailboxIdsMap,
				$crmFilterMap[(int)$mailbox['ID']] ?? false,
				$migrationStatuses[(int)$mailbox['ID']] ?? null,
				$adminMigrationStatuses[(int)$mailbox['ID']] ?? null,
				$canReadAdminProgress,
				$canShowHiddenAdminProgress,
			);
		}

		return $rows;
	}

	public function getTotalCount(array $filterData = []): int
	{
		$query = $this->buildMailboxesWithOwnersQuery();
		$this->applyFilterToQuery($query, $filterData);

		$hideProblemMailboxes = ($filterData['HIDE_PROBLEM_MAILBOXES'] ?? '') === 'Y';
		if ($hideProblemMailboxes)
		{
			$problemIds = $this->getAllProblemMailboxIds();
			if (!empty($problemIds))
			{
				$query->whereNotIn('ID', $problemIds);
			}
		}

		$query->setSelect([new ExpressionField('CNT', 'COUNT(DISTINCT %s)', 'ID')]);

		$result = $query->exec()->fetch();
		$mailboxCount = (int)($result['CNT'] ?? 0);

		$showConnectionRequests = ($filterData['CONNECTION_REQUESTS'] ?? '') !== 'N';
		$requestCount = $showConnectionRequests
			? $this->getMailboxConnectionRequestsTotalCount()
			: 0;

		return $mailboxCount + $requestCount;
	}

	/**
	 * @return array{
	 *     daily_limits: array<string, int|null>,
	 *     monthly_limit: int|null
	 * }
	 */
	public function getEmailLimits(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$monthlyLimit = null;
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			$monthlyLimit = $this->getMonthlySendingQuota();
		}

		$dailyLimits = $this->getEmailDailyLimits($emails);

		return [
			'daily_limits' => $dailyLimits,
			'monthly_limit' => $monthlyLimit,
		];
	}

	/**
	 * @return array<string, array{
	 *     daily_sent: int,
	 *     monthly_sent: int,
	 *     daily_limit: int|null,
	 *     monthly_limit: int|null
	 * }>
	 */
	public function getEmailLimitsAndCounters(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$dailyCounters = $this->getDailySentCount($emails);
		$monthlyCounters = $this->getMonthlySentCount($emails);
		$limits = $this->getEmailLimits($emails);

		$result = [];
		foreach ($emails as $email)
		{
			$result[$email] = [
				'daily_sent' => $dailyCounters[$email] ?? 0,
				'monthly_sent' => $monthlyCounters[$email] ?? 0,
				'daily_limit' => $limits['daily_limits'][$email] ?? null,
				'monthly_limit' => $limits['monthly_limit'] ?? null,
			];
		}

		return $result;
	}

	/**
	 * @return array<array{
	 *     ID: int,
	 *     ENTITIES_DATA: array,
	 *     OWNER_DATA: array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     },
	 *     EMAIL: string,
	 *     COUNTERS: array{
	 *         EMAIL: array{
	 *             value: int,
	 *             isOverLimit: bool
	 *         }
	 *     },
	 *     SENT_LIMITS_AND_COUNTERS: array{
	 *         daily_sent: int,
	 *         monthly_sent: int,
	 *         daily_limit: int|null,
	 *         monthly_limit: int|null
	 *     },
	 *     LAST_ACTIVITY: int|null,
	 *     MAILBOX_NAME: string,
	 *     CRM_ENABLED: 'Y'|'N',
	 *     CRM_FILTER_ACTIVE: bool,
	 *     HAS_ERROR: bool,
	 *     CRM_LEAD_RESP_DATA: array<array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     }>,
	 *     SENDER_NAME: string,
	 *     VOLUME_MB: string
	 * }>
	 */
	private function prepareGridRow(
		array $mailbox,
		array $entitiesData,
		array $crmLeadRespData = [],
		?User $ownerData = null,
		array $errorMailboxIdsMap = [],
		bool $isCrmFilterActive = false,
		?MigrationStatus $migrationStatus = null,
		?string $adminMigrationStatus = null,
		bool $canReadAdminProgress = false,
		bool $canShowHiddenAdminProgress = false,
	): array
	{
		$dataFromOptions = $this->extractDataFromOptions($mailbox);

		$entitiesFormattedData = [];
		foreach ($entitiesData as $userData)
		{
			$entitiesFormattedData[] = $userData->toArray();
		}

		$crmLeadRespFormattedData = [];
		foreach ($crmLeadRespData as $userData)
		{
			$crmLeadRespFormattedData[] = $userData->toArray();
		}

		$ownerFormattedData = [
			'ID' => $mailbox['OWNER_ID'],
			'NAME' => $mailbox['OWNER_NAME'],
			'LAST_NAME' => $mailbox['OWNER_LAST_NAME'],
			'LOGIN' => $mailbox['OWNER_LOGIN'],
		];

		if ($ownerData)
		{
			$ownerFormattedData = $ownerData->toArray();
		}

		$actualCount = (int)$mailbox['UNSEEN_CNT'];
		$volumeMb = round((float)$mailbox['TOTAL_VOLUME_BYTES'] / (1024 * 1024), 2);

		$isOrphan = \Bitrix\Mail\Helper\OrphanedMailboxLifecycle::isOrphan($mailbox);

		return [
			'ID' => (int)$mailbox['ID'],
			'ENTITIES_DATA' => $entitiesFormattedData,
			'OWNER_DATA' => $ownerFormattedData,
			'OWNER_GENDER' => (string)($mailbox['OWNER_GENDER'] ?? ''),
			'IS_ORPHAN' => $isOrphan,
			'EMAIL' => $mailbox['EMAIL'],
			'SERVICE_NAME' => $mailbox['SERVICE_NAME']
				?? \Bitrix\Mail\Internal\Service\SourceGeneration\ActiveMailboxService::getUnboundServiceName(
					$mailbox,
					[
						'ID' => $mailbox['ACTIVE_GENERATION_ID'],
						'MAILBOX_ID' => $mailbox['GENERATION_MAILBOX_ID'],
						'STATUS' => $mailbox['GENERATION_STATUS'],
						'SERVICE_NAME' => $mailbox['GENERATION_SERVICE_NAME'],
						'OPERATION_ID' => $mailbox['GENERATION_OPERATION_ID'],
					],
				),
			'COUNTERS' => [
				'EMAIL' => [
					'value' => min($actualCount, self::DEFAULT_UNSEEN_LIMIT),
					'isOverLimit' => $actualCount > self::DEFAULT_UNSEEN_LIMIT,
				],
			],
			'SENT_LIMITS_AND_COUNTERS' => $mailbox['SENT_LIMITS_AND_COUNTERS'],
			'LAST_ACTIVITY' => $mailbox['LAST_ACTIVITY'] ? $mailbox['LAST_ACTIVITY']->getTimestamp() : null,
			'MAILBOX_NAME' => $mailbox['NAME'],
			'CRM_ENABLED' => $dataFromOptions['crmEnabled'],
			'CRM_FILTER_ACTIVE' => $isCrmFilterActive,
			'CRM_LEAD_RESP_DATA' => $crmLeadRespFormattedData,
			'SENDER_NAME' => $mailbox['USERNAME'],
			'VOLUME_MB' => Loc::getMessage(
				'MAIL_MAILBOX_LIST_COLUMN_VOLUME_MB_DATA_TYPE',
				['#AMOUNT_OF_DATA#' => $volumeMb],
			),
			'HAS_ERROR' => isset($errorMailboxIdsMap[$mailbox['ID']]),
			'CAN_EDIT' => $mailbox['CAN_EDIT'] ?? false,
			'MIGRATION_STATUS' => $migrationStatus?->publicStatus,
			'MIGRATION_ACTIVE' => $migrationStatus?->visibility === 'active',
			'MIGRATION_ADMIN_PROGRESS_AVAILABLE' => $adminMigrationStatus !== null,
			'MIGRATION_ADMIN_PROGRESS_ALLOWED' => $canReadAdminProgress,
			'MIGRATION_ADMIN_PROGRESS_EARLY_VISIBLE' => $canShowHiddenAdminProgress,
			'MIGRATION_ADMIN_STATUS' => $adminMigrationStatus,
		];
	}

	/**
	 * @return array{
	 *     crmEnabled: 'Y'|'N',
	 *     crmLeadResp: array<int>
	 * }
	 */
	private function extractDataFromOptions(array $mailbox): array
	{
		$options = $mailbox['OPTIONS'];
		$crmEnabled = $this->isCrmIntegrationEnabled($mailbox) ? 'Y' : 'N';
		$crmLeadResp = [];

		if ($crmEnabled === 'Y')
		{
			$crmLeadResp = $options['crm_lead_resp'] ?? [];
		}

		return [
			'crmEnabled' => $crmEnabled,
			'crmLeadResp' => $crmLeadResp,
		];
	}

	private function isCrmIntegrationEnabled(array $mailbox): bool
	{
		$flags = $mailbox['OPTIONS']['flags'] ?: [];
		$crmEnabledFlag = 'crm_connect';

		if (in_array($crmEnabledFlag, $flags, true))
		{
			return true;
		}

		return !empty($mailbox['__crm']);
	}

	private function getCrmConnectRegexpSql(): string
	{
		$crmConnectRegexp = 's:5:"flags";a:[0-9]+:\\{.*s:11:"crm_connect".*\\}';

		return (new SqlExpression('?s', $crmConnectRegexp))->compile();
	}

	private function getCrmLeadRespRegexpSql(int $userId): string
	{
		$pattern = sprintf(
			's:13:"crm_lead_resp";a:[0-9]+:\\{.*i:[0-9]+;i:%d;.*\\}',
			$userId,
		);

		return (new SqlExpression('?s', $pattern))->compile();
	}

	private function buildMailboxesWithOwnersQuery(
		bool $includeInactive = false,
		bool $applyAccessFilter = true,
	): Query
	{
		$typeFile = \Bitrix\Disk\Internals\ObjectTable::TYPE_FILE;
		$deletedTypeNone = \Bitrix\Disk\Internals\ObjectTable::DELETED_TYPE_NONE;
		$moduleId = 'mail';
		$entityType = 'Bitrix\\\Mail\\\Disk\\\ProxyType\\\Mail';
		$sqlHelper = Application::getConnection()->getSqlHelper();
		$mailboxIdCast = $sqlHelper->castToChar('%s');

		$sqlTotalVolumeBytes = <<<SQL
		(
			SELECT COALESCE(SUM(F.FILE_SIZE), 0)
			FROM b_mail_message MM
			LEFT JOIN b_mail_msg_attachment MA ON MA.MESSAGE_ID = MM.ID
			LEFT JOIN b_file F ON F.ID = MA.FILE_ID
			WHERE MM.MAILBOX_ID = %s
		)
		+
		(
			SELECT COALESCE(SUM(COALESCE(O.SIZE, 0) + COALESCE(PF.FILE_SIZE, 0)), 0)
			FROM b_disk_storage S
			LEFT JOIN b_disk_object O ON O.STORAGE_ID = S.ID AND O.TYPE = {$typeFile} AND O.DELETED_TYPE = {$deletedTypeNone}
			LEFT JOIN b_file PF ON PF.ID = O.PREVIEW_ID
			WHERE S.ENTITY_ID = {$mailboxIdCast} AND S.MODULE_ID = '{$moduleId}' AND S.ENTITY_TYPE = '{$entityType}'
		)
		SQL;

		$query =
			MailboxTable::query()
				->registerRuntimeField(
					new \Bitrix\Main\ORM\Fields\ExpressionField(
						'TOTAL_VOLUME_BYTES',
						$sqlTotalVolumeBytes,
						['ID', 'ID'],
					),
				)
				->registerRuntimeField(
					'OWNER',
					[
						'data_type' => UserTable::class,
						'reference' => [
							'=this.USER_ID' => 'ref.ID',
						],
						'join_type' => 'LEFT',
					],
				)
				->registerRuntimeField(
					'ENTITY_OPTIONS',
					[
						'data_type' => MailEntityOptionsTable::class,
						'reference' => [
							'=this.ID' => 'ref.MAILBOX_ID',
							'=ref.PROPERTY_NAME' => ['?', 'SYNC_STATUS'],
							'=ref.ENTITY_TYPE' => ['?', 'MAILBOX'],
						],
						'join_type' => 'LEFT',
					],
				)
				->registerRuntimeField(
					new \Bitrix\Main\ORM\Fields\ExpressionField(
						'UNSEEN_CNT',
						"(SELECT COALESCE(SUM(VALUE), 0) FROM b_mail_counter WHERE ENTITY_TYPE = 'MAILBOX' AND ENTITY_ID = {$mailboxIdCast})",
						['ID'],
					),
				)
				->registerRuntimeField(
					'ACTIVE_SOURCE',
					[
						'data_type' => \Bitrix\Mail\Internals\MailboxSourceGenerationTable::class,
						'reference' => ['=this.ACTIVE_GENERATION_ID' => 'ref.ID'],
						'join_type' => 'LEFT',
					],
				)
				->registerRuntimeField(
					'SERVICE',
					[
						'data_type' => MailServicesTable::class,
						'reference' => [
							'=this.SERVICE_ID' => 'ref.ID',
						],
						'join_type' => 'LEFT',
					],
				)
				->setSelect([
					'ID',
					'NAME',
					'USERNAME',
					'EMAIL',
					'SERVER_TYPE',
					'PASSWORD',
					'SERVICE_NAME' => 'SERVICE.NAME',
					'SERVICE_ID',
					'ACTIVE_GENERATION_ID',
					'GENERATION_MAILBOX_ID' => 'ACTIVE_SOURCE.MAILBOX_ID',
					'GENERATION_STATUS' => 'ACTIVE_SOURCE.STATUS',
					'GENERATION_SERVICE_NAME' => 'ACTIVE_SOURCE.SERVICE_NAME',
					'GENERATION_OPERATION_ID' => 'ACTIVE_SOURCE.OPERATION_ID',
					'OPTIONS',
					'OWNER_ID' => 'USER_ID',
					'OWNER_NAME' => 'OWNER.NAME',
					'OWNER_LAST_NAME' => 'OWNER.LAST_NAME',
					'OWNER_LOGIN' => 'OWNER.LOGIN',
					'OWNER_ACTIVE' => 'OWNER.ACTIVE',
					'OWNER_GENDER' => 'OWNER.PERSONAL_GENDER',
					'LAST_ACTIVITY' => 'ENTITY_OPTIONS.DATE_INSERT',
					'TOTAL_VOLUME_BYTES',
					'UNSEEN_CNT',
				])
		;

		if (!$includeInactive)
		{
			$query->where('ACTIVE', 'Y');
		}
		if ($applyAccessFilter)
		{
			$this->applyNodeUserFilter($query);
		}

		return $query;
	}

	/**
	 * @return array<string, array<array{
	 *     MAILBOX_ID: string,
	 *     ACCESS_CODE: string,
	 *     ENTITY_TYPE: string,
	 *     ENTITY_ID: int,
	 * }>>
	 */
	private function getEntityAccessData(array $mailboxIds): array
	{
		$query =
			MailboxAccessTable::query()
				->setSelect([
					'MAILBOX_ID',
					'ACCESS_CODE',
				])
				->whereIn('MAILBOX_ID', $mailboxIds)
				->where('TASK_ID', 0)
		;

		$result = $query->exec();
		$entityAccessData = [];

		$userPattern = sprintf("/%s/", AccessCode::AC_USER);
		$departmentPattern = sprintf("/%s/", AccessCode::AC_DEPARTMENT);
		$allDepartmentPattern = sprintf("/%s/", AccessCode::AC_ALL_DEPARTMENT);

		while ($row = $result->fetch())
		{
			$accessCode = $row['ACCESS_CODE'];
			$entityType = '';
			$entityId = 0;

			if (preg_match($userPattern, $accessCode, $matches))
			{
				$entityType = self::USER_ENTITY;
				$entityId = (int)$matches[2];
			}
			elseif (
				preg_match($departmentPattern, $accessCode, $matches)
				|| preg_match($allDepartmentPattern, $accessCode, $matches)
			)
			{
				$entityType = self::DEPARTMENT_ENTITY;
				$entityId = (int)$matches[2];
			}

			if ($entityType && $entityId)
			{
				$entityAccessData[$entityType][] = [
					'MAILBOX_ID' => (int)$row['MAILBOX_ID'],
					'ACCESS_CODE' => $accessCode,
					'ENTITY_TYPE' => $entityType,
					'ENTITY_ID' => $entityId,
				];
			}
		}

		return $entityAccessData;
	}

	/**
	 * @return array<string, int>
	 */
	private function getDailySentCount(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$date = new Type\Date();

		$query =
			Internal\SenderSendCounterTable::query()
				->setSelect([
					'EMAIL',
					'CNT',
				])
				->where('DATE_STAT', $date)
				->whereIn('EMAIL', $emails)
		;

		$result = $query->fetchAll();
		$counters = [];

		foreach ($result as $item)
		{
			$counters[$item['EMAIL']] = (int)($item['CNT'] ?? 0);
		}

		return $counters;
	}

	/**
	 * @return array<string, int>
	 */
	private function getMonthlySentCount(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$date = new Type\Date(date("01.m.Y"), "d.m.Y");

		$query =
			Internal\SenderSendCounterTable::query()
				->setSelect([
					'EMAIL',
					'TOTAL_CNT' => new ExpressionField('TOTAL_CNT', 'SUM(CNT)'),
				])
				->where('DATE_STAT', '>=', $date)
				->whereIn('EMAIL', $emails)
				->addGroup('EMAIL')
		;

		$result = $query->fetchAll();
		$counters = [];

		foreach ($result as $item)
		{
			$counters[$item['EMAIL']] = (int)$item['TOTAL_CNT'];
		}

		return $counters;
	}

	/**
	 * @return array<string, int|null>
	 */
	private function getEmailDailyLimits(array $emails): array
	{
		if (empty($emails))
		{
			return [];
		}

		$validEmails = [];
		$limits = [];

		foreach ($emails as $email)
		{
			$address = new Address($email);
			if ($address->validate())
			{
				$validEmail = $address->getEmail();
				$validEmails[] = $validEmail;
				$limits[$validEmail] = null;
			}
			else
			{
				$limits[$email] = null;
			}
		}

		if (empty($validEmails))
		{
			return $limits;
		}

		$query =
			SenderTable::query()
				->setSelect([
					'EMAIL',
					'OPTIONS',
					'ID',
				])
				->where('IS_CONFIRMED', true)
				->whereIn('EMAIL', $validEmails)
				->setOrder([
					'EMAIL' => 'ASC',
					'ID' => 'DESC',
				])
		;

		$result = $query->fetchAll();
		$processedEmails = [];

		foreach ($result as $item)
		{
			$email = $item['EMAIL'];

			if (!isset($processedEmails[$email]) && isset($item['OPTIONS']['smtp']['limit']))
			{
				$limit = (int)$item['OPTIONS']['smtp']['limit'];
				$limits[$email] = max($limit, 0);
				$processedEmails[$email] = true;
			}
		}

		return $limits;
	}

	private function getMonthlySendingQuota(): ?int
	{
		static $limit = null;

		if (is_null($limit))
		{
			$counter = new MailCounter();
			$limit = $counter->getLimit();
		}

		return $limit;
	}

	/**
	 * @return array<array{
	 *     ID: int,
	 *     ENTITIES_DATA: array,
	 *     OWNER_DATA: array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     },
	 *     EMAIL: string,
	 *     COUNTERS: array{
	 *         EMAIL: array{
	 *             value: int,
	 *             isOverLimit: bool
	 *         }
	 *     },
	 *     SENT_LIMITS_AND_COUNTERS: array{
	 *         daily_sent: int,
	 *         monthly_sent: int,
	 *         daily_limit: int|null,
	 *         monthly_limit: int|null
	 *     },
	 *     LAST_ACTIVITY: int|null,
	 *     MAILBOX_NAME: string,
	 *     CRM_ENABLED: 'Y'|'N',
	 *     CRM_LEAD_RESP_DATA: array<array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{
	 *             src: string,
	 *             width: int,
	 *             height: int,
	 *             size: int,
	 *         },
	 *         pathToProfile: string,
	 *     }>,
	 *     SENDER_NAME: string,
	 *     VOLUME_MB: string
	 * }>
	 */
	private function getMailboxesWithOwners(
		int $limit,
		int $offset,
		array $filterData,
		array $includeOnlyIds = [],
		array $excludeIds = [],
	): array
	{
		$query = $this->buildMailboxesWithOwnersQuery();
		$query->setLimit($limit);
		$query->setOffset($offset);
		$query->setOrder(['OWNER_ACTIVE' => 'ASC', 'ID' => 'DESC']);

		if (!empty($includeOnlyIds))
		{
			$query->whereIn('ID', $includeOnlyIds);
		}

		if (!empty($excludeIds))
		{
			$query->whereNotIn('ID', $excludeIds);
		}

		$this->applyFilterToQuery($query, $filterData);

		return $query->fetchAll();
	}

	/**
	 * @return int[]
	 */
	private function getAllProblemMailboxIds(): array
	{
		$rows = MailEntityOptionsTable::query()
			->setSelect(['ENTITY_ID'])
			->where('ENTITY_TYPE', MailEntityOptionsTable::MAILBOX_TYPE_NAME)
			->where('PROPERTY_NAME', MailEntityOptionsTable::PROBLEM_STATUS_PROPERTY_NAME)
			->where('VALUE', 'Y')
			->fetchAll()
		;

		return array_map('intval', array_column($rows, 'ENTITY_ID'));
	}

	/**
	 * @param int[] $problemMailboxIds
	 */
	private function getFilteredProblemMailboxCount(array $problemMailboxIds, array $filterData): int
	{
		if (empty($problemMailboxIds))
		{
			return 0;
		}

		$query = $this->buildMailboxesWithOwnersQuery();
		$this->applyFilterToQuery($query, $filterData);
		$query->whereIn('ID', $problemMailboxIds);
		$query->setSelect([new ExpressionField('CNT', 'COUNT(DISTINCT %s)', 'ID')]);

		$result = $query->exec()->fetch();

		return (int)($result['CNT'] ?? 0);
	}

	private function applyFilterToQuery(Query $query, array $filterData): void
	{
		if (empty($filterData))
		{
			return;
		}

		foreach ($filterData as $field => $value)
		{
			if (empty($value) && $value !== '0')
			{
				continue;
			}

			switch ($field)
			{
				case 'EMAIL':
					if (is_string($value))
					{
						$this->applyEmailFilterToQuery($query, $value);
					}

					break;

				case 'SENDER_NAME':
					if (is_string($value))
					{
						$query->whereLike('USERNAME', '%' . $value . '%');
					}

					break;

				case 'OWNER':
					if (is_array($value) && !empty($value))
					{
						$userIds = $this->extractUserIdsFromFilterValue($value);
						if (!empty($userIds))
						{
							$query->whereIn('USER_ID', $userIds);
						}
					}

					break;

				case 'LAST_SYNC_datesel':
					if (!empty($value) && is_string($value))
					{
						$lastSyncFrom = $filterData['LAST_SYNC_from'];
						if (!empty($lastSyncFrom))
						{
							try
							{
								$dateFrom = new Type\DateTime($lastSyncFrom);
								$query->where('ENTITY_OPTIONS.DATE_INSERT', '>=', $dateFrom);
							}
							catch (\Exception $e)
							{
							}
						}

						$lastSyncTo = $filterData['LAST_SYNC_to'];
						if (!empty($lastSyncTo))
						{
							try
							{
								$dateTo = new Type\DateTime($lastSyncTo);
								$query->where('ENTITY_OPTIONS.DATE_INSERT', '<=', $dateTo);
							}
							catch (\Exception $e)
							{
							}
						}

					}

					break;

				case 'CRM_INTEGRATION':
					$sqlHelper = Application::getConnection()->getSqlHelper();
					$crmConnectRegexpSql = $this->getCrmConnectRegexpSql();

					if ($value === 'Y')
					{
						$query->whereExpr($sqlHelper->getRegexpOperator('%s', $crmConnectRegexpSql), ['OPTIONS']);
					}
					elseif ($value === 'N')
					{
						$subFilter = new ConditionTree();
						$subFilter->logic(ConditionTree::LOGIC_OR);
						$subFilter->whereNotLike('OPTIONS', '%s:5:"flags"%');
						$subFilter->whereExpr(
							sprintf('NOT (%s)', $sqlHelper->getRegexpOperator('%s', $crmConnectRegexpSql)),
							['OPTIONS'],
						);
						$query->where($subFilter);
					}

					break;

				case 'ACCESS_USERS':
					if (is_array($value) && !empty($value))
					{
						$userIds = $this->extractUserIdsFromFilterValue($value, 'U');

						if (!empty($userIds))
						{
							$query->registerRuntimeField(
								'ACCESS_FILTER',
								[
									'data_type' => MailboxAccessTable::class,
									'reference' => [
										'=this.ID' => 'ref.MAILBOX_ID',
									],
									'join_type' => 'INNER',
								],
							);
							$query->whereIn('ACCESS_FILTER.ACCESS_CODE', $userIds);
						}
					}

					break;

				case 'CRM_QUEUE':
					if (is_array($value) && !empty($value))
					{
						$userIds = $this->extractUserIdsFromFilterValue($value);

						if (!empty($userIds))
						{
							$sqlHelper = Application::getConnection()->getSqlHelper();
							$crmConnectRegexpSql = $this->getCrmConnectRegexpSql();

							$queueFilter = new ConditionTree();
							$queueFilter->whereExpr($sqlHelper->getRegexpOperator('%s', $crmConnectRegexpSql), ['OPTIONS']);

							$userQueueFilter = new ConditionTree();
							$userQueueFilter->logic(ConditionTree::LOGIC_OR);
							foreach ($userIds as $id)
							{
								$patternSql = $this->getCrmLeadRespRegexpSql((int)$id);
								$userQueueFilter->whereExpr($sqlHelper->getRegexpOperator('%s', $patternSql), ['OPTIONS']);
							}

							$queueFilter->where($userQueueFilter);
							$query->where($queueFilter);
						}
					}

					break;

				case 'DISK_SIZE_numsel':
					if (empty($value))
					{
						break;
					}

					$bytesInMb = 1024 * 1024;

					$fromMb = null;
					$fromBytes = null;
					$toBytes = null;

					if (is_numeric($filterData['DISK_SIZE_from']))
					{
						$fromMb = (float)$filterData['DISK_SIZE_from'];
						$fromBytes = (float)$filterData['DISK_SIZE_from'] * $bytesInMb;
					}

					if (is_numeric($filterData['DISK_SIZE_to']))
					{
						$toBytes = (float)$filterData['DISK_SIZE_to'] * $bytesInMb;
					}

					switch ($value)
					{
						case 'more':
							if ($fromBytes !== null)
							{
								$query->having('TOTAL_VOLUME_BYTES', '>', $fromBytes);
							}

							break;
						case 'less':
							if ($toBytes !== null)
							{
								$query->having('TOTAL_VOLUME_BYTES', '<', $toBytes);
							}

							break;
						case 'exact':
							if ($fromBytes !== null)
							{
								$lowerBoundBytes = ($fromMb - 0.005) * $bytesInMb;
								$upperBoundBytes = ($fromMb + 0.005) * $bytesInMb;

								$query->having('TOTAL_VOLUME_BYTES', '>=', $lowerBoundBytes);
								$query->having('TOTAL_VOLUME_BYTES', '<', $upperBoundBytes);
							}

							break;
						case 'range':
							if ($fromBytes !== null && $toBytes !== null)
							{
								$query->having('TOTAL_VOLUME_BYTES', '>=', $fromBytes);
								$query->having('TOTAL_VOLUME_BYTES', '<=', $toBytes);
							}

							break;
					}

				case 'FIND':
					if (!Content::canUseFulltextSearch($value))
					{
						break;
					}

					$query->registerRuntimeField(
						'MAILBOX_SEARCH_INDEX',
						[
							'data_type' => MailboxListSearchIndexTable::class,
							'reference' => [
								'=this.ID' => 'ref.MAILBOX_ID',
							],
							'join_type' => 'INNER',
						],
					);
					$query->whereMatch('MAILBOX_SEARCH_INDEX.SEARCH_INDEX', MailboxSearchIndexHelper::prepareStringToSearch($value));

					break;

				default:
					break;
			}
		}
	}

	/**
	 * The value holds either a single substring typed in the filter or a comma separated list of
	 * addresses passed from another screen. A typed substring keeps the LIKE search, a machine made
	 * list of complete addresses is matched exactly and independently of the stored letter case.
	 */
	private function applyEmailFilterToQuery(Query $query, string $value): void
	{
		$emails = array_filter(
			array_map('trim', explode(',', $value)),
			static fn(string $email): bool => $email !== '',
		);

		if (count($emails) < 2)
		{
			$query->whereLike('EMAIL', '%' . $value . '%');

			return;
		}

		$query
			->registerRuntimeField(new ExpressionField('EMAIL_LOWER', 'LOWER(%s)', 'EMAIL'))
			->whereIn('EMAIL_LOWER', array_values(array_unique(array_map('mb_strtolower', $emails))))
		;
	}

	private function extractUserIdsFromFilterValue(array $values, ?string $accessCode = ''): array
	{
		$userIds = [];
		foreach ($values as $value)
		{
			if (is_string($value) && str_starts_with($value, 'U'))
			{
				$userIds[] = $accessCode . (int)substr($value, 1);
			}
			elseif (is_numeric($value))
			{
				$userIds[] = $accessCode . (int)$value;
			}
		}

		return array_filter(array_unique($userIds));
	}

	private function applyNodeUserFilter(Query $query): void
	{
		$accessibleUser = $this->accessController->getUser();
		$permissionValue = MailboxAccess::getPermissionValue(
			PermissionDictionary::MAIL_MAILBOX_LIST_ITEM_VIEW,
			$accessibleUser->getUserId(),
		);

		if ($permissionValue === PermissionVariablesDictionary::VARIABLE_NONE)
		{
			$query->where('USER_ID', $this->currentUserId);

			return;
		}

		if ($permissionValue === PermissionVariablesDictionary::VARIABLE_ALL)
		{
			return;
		}

		$nodeIds = Container::getNodeRepository()->findAllByUserId($this->currentUserId)->getIds();
		if (empty($nodeIds))
		{
			return;
		}

		if ($permissionValue === PermissionVariablesDictionary::VARIABLE_SELF_DEPARTMENTS)
		{
			$subQuery = NodeMemberTable::query()
				->setSelect(['ENTITY_ID'])
				->where('ENTITY_TYPE', MemberEntityType::USER->value)
				->whereIn('NODE_ID', $nodeIds)
				->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
				->setDistinct()
			;

			$query->whereIn('USER_ID', $subQuery);

			return;
		}

		if ($permissionValue === PermissionVariablesDictionary::VARIABLE_DEPARTMENT_WITH_SUBDEPARTMENTS)
		{
			$descendantsQuery = NodePathTable::query()
				->setSelect(['CHILD_ID'])
				->whereIn('PARENT_ID', $nodeIds)
				->where('DEPTH', '>=', 0)
				->where('CHILD_NODE.TYPE', NodeEntityType::DEPARTMENT->value)
				->setDistinct()
			;

			$membersSubQuery = NodeMemberTable::query()
				->setSelect(['ENTITY_ID'])
				->where('ENTITY_TYPE', MemberEntityType::USER->value)
				->whereIn('NODE_ID', $descendantsQuery)
				->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
				->setDistinct()
			;

			$query->whereIn('USER_ID', $membersSubQuery);

			return;
		}

		$query->where('USER_ID', $this->currentUserId);
	}

	private function setCanEditFlag(array &$mailboxes): void
	{
		$accessibleUser = $this->accessController->getUser();
		$permissionValue = MailboxAccess::getPermissionValue(
			PermissionDictionary::MAIL_MAILBOX_LIST_ITEM_EDIT,
			$accessibleUser->getUserId(),
		);

		if ($permissionValue === PermissionVariablesDictionary::VARIABLE_ALL)
		{
			$this->fillCanEditFlag($mailboxes);

			return;
		}

		$availableToEditOwnersIds = [$this->currentUserId];
		$nodeIds = Container::getNodeRepository()->findAllByUserId($this->currentUserId)->getIds();

		if ($permissionValue !== PermissionVariablesDictionary::VARIABLE_NONE && !empty($nodeIds))
		{
			$allOwnersIds = array_unique(array_column($mailboxes, 'OWNER_ID'));

			if ($permissionValue === PermissionVariablesDictionary::VARIABLE_SELF_DEPARTMENTS)
			{
				$query = NodeMemberTable::query()
					->setSelect(['ENTITY_ID'])
					->where('ENTITY_TYPE', MemberEntityType::USER->value)
					->whereIn('NODE_ID', $nodeIds)
					->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
					->whereIn('ENTITY_ID', $allOwnersIds)
					->setDistinct()
				;

				$rows = $query->fetchAll();
				$availableToEditOwnersIds = array_merge(
					$availableToEditOwnersIds,
					array_map('intval', array_column($rows, 'ENTITY_ID')),
				);
			}
			elseif ($permissionValue === PermissionVariablesDictionary::VARIABLE_DEPARTMENT_WITH_SUBDEPARTMENTS)
			{
				$descendantsQuery = NodePathTable::query()
					->setSelect(['CHILD_ID'])
					->whereIn('PARENT_ID', $nodeIds)
					->where('DEPTH', '>=', 0)
					->where('CHILD_NODE.TYPE', NodeEntityType::DEPARTMENT->value)
					->setDistinct()
				;

				$query = NodeMemberTable::query()
					->setSelect(['ENTITY_ID'])
					->where('ENTITY_TYPE', MemberEntityType::USER->value)
					->whereIn('NODE_ID', $descendantsQuery)
					->where('NODE.TYPE', NodeEntityType::DEPARTMENT->value)
					->whereIn('ENTITY_ID', $allOwnersIds)
					->setDistinct()
				;

				$rows = $query->fetchAll();
				$availableToEditOwnersIds = array_merge(
					$availableToEditOwnersIds,
					array_map('intval', array_column($rows, 'ENTITY_ID')),
				);
			}
		}

		$this->fillCanEditFlag(
			$mailboxes,
			function (array $mailbox) use ($availableToEditOwnersIds): bool {
				return in_array((int)($mailbox['OWNER_ID'] ?? 0), $availableToEditOwnersIds, true);
			},
		);
	}

	private function fillCanEditFlag(array &$mailboxes, ?\Closure $conditionCallback = null): void
	{
		foreach ($mailboxes as &$mailbox)
		{
			if ($conditionCallback !== null && !($conditionCallback)($mailbox))
			{
				continue;
			}

			$mailbox['CAN_EDIT'] = true;
		}
	}

	/**
	 * @return array<array{
	 *     ID: string,
	 *     REQUEST_ID: int,
	 *     IS_CONNECTION_REQUEST: true,
	 *     OWNER_DATA: ?array{
	 *         id: int,
	 *         name: string,
	 *         avatar: array{src: string, width: int, height: int, size: int},
	 *         pathToProfile: string,
	 *     },
	 *     REQUESTER_ID: int,
	 *     COMMENT: ?string,
	 *     CREATED_AT: \Bitrix\Main\Type\DateTime,
	 * }>
	 */
	private function getMailboxConnectionRequests(int $limit, int $offset): array
	{
		if (!$this->isResponsibleAdmin())
		{
			return [];
		}

		$requests = $this->connectionRequestService->getPendingRequestsPaginated($limit, $offset);

		if (empty($requests))
		{
			return [];
		}

		$requesterIds = array_unique(array_column($requests, 'REQUESTER_ID'));
		$users = $this->userProvider->getEntitiesInfo($requesterIds);

		$rows = [];
		foreach ($requests as $request)
		{
			$requesterData = $users[(string)$request['REQUESTER_ID']] ?? null;

			$rows[] = [
				'ID' => sprintf('request_%u', $request['ID']),
				'REQUEST_ID' => (int)$request['ID'],
				'IS_CONNECTION_REQUEST' => true,
				'OWNER_DATA' => $requesterData?->toArray(),
				'REQUESTER_ID' => (int)$request['REQUESTER_ID'],
				'COMMENT' => $request['COMMENT'],
				'CREATED_AT' => $request['CREATED_AT'],
			];
		}

		return $rows;
	}

	private function getMailboxConnectionRequestsTotalCount(): int
	{
		if (!$this->isResponsibleAdmin())
		{
			return 0;
		}

		return $this->connectionRequestService->getPendingCount();
	}

	private function isResponsibleAdmin(): bool
	{
		return $this->connectionRequestService->isResponsibleAdmin();
	}
}
