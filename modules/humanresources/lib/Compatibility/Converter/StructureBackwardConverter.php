<?php

namespace Bitrix\HumanResources\Compatibility\Converter;

use Bitrix\HumanResources\Builder\Structure\Filter\Column\IdFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeFilter;
use Bitrix\HumanResources\Builder\Structure\Filter\NodeMemberFilter;
use Bitrix\HumanResources\Builder\Structure\NodeMemberDataBuilder;
use Bitrix\HumanResources\Compatibility\Adapter\StructureBackwardAdapter;
use Bitrix\HumanResources\Compatibility\Utils\DepartmentBackwardAccessCode;
use Bitrix\HumanResources\Enum\LoggerEntityType;
use Bitrix\HumanResources\Enum\NodeActiveFilter;
use Bitrix\HumanResources\Internals\Service\Container as InternalContainer;
use Bitrix\HumanResources\Exception\CompanyStructureNotFoundException;
use Bitrix\HumanResources\Exception\CreationFailedException;
use Bitrix\HumanResources\Exception\ElementNotFoundException;
use Bitrix\HumanResources\Item;
use Bitrix\HumanResources\Item\Collection\NodeCollection;
use Bitrix\HumanResources\Item\Node;
use Bitrix\HumanResources\Item\NodeMember;
use Bitrix\HumanResources\Item\Structure;
use Bitrix\HumanResources\Model\NodeBackwardAccessCodeTable;
use Bitrix\HumanResources\Repository\NodeRepository;
use Bitrix\HumanResources\Repository\RoleRepository;
use Bitrix\HumanResources\Repository\StructureRepository;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Repository\NodeMemberRepository;
use Bitrix\HumanResources\Service\NodeService;
use Bitrix\HumanResources\Service\StructureWalkerService;
use Bitrix\HumanResources\Type\MemberEntityType;
use Bitrix\HumanResources\Type\NodeEntityType;
use Bitrix\HumanResources\Contract\Util\Logger;
use Bitrix\HumanResources\Config;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;

class StructureBackwardConverter
{
	private ?NodeService $nodeService;
	private ?NodeRepository $nodeRepository;
	private ?StructureRepository $structureRepository;
	private ?NodeMemberRepository $nodeMemberRepository;
	private ?StructureWalkerService $structureWalkerService;
	private ?RoleRepository $roleRepository;
	private Logger $logger;

	/** @var array<int>  */
	private array $newNodeMap = [];

	private array $nodesToComplete = [];

	private static ?int $structureId = null;
	private static array $roles;

	private const MODULE_NAME = 'humanresources';
	private const DEPUTY_HEAD_ROLE_NAME = 'DEPUTY_HEAD';
	private const EMPLOYEE_BATCH = 500;

	public function __construct(
		?NodeService $nodeService = null,
		?StructureRepository $structureRepository = null,
		?NodeMemberRepository $nodeMemberRepository = null,
		?RoleRepository $roleRepository = null,
		?NodeRepository $nodeRepository = null,
		?StructureWalkerService $structureWalkerService = null,
		?Logger $logger = null,
	)
	{
		$this->nodeService = $nodeService ?? Container::getNodeService();
		$this->structureRepository = $structureRepository ?? Container::getStructureRepository();
		$this->nodeMemberRepository = $nodeMemberRepository ?? Container::getNodeMemberRepository();
		$this->roleRepository = $roleRepository ?? Container::getRoleRepository();
		$this->nodeRepository = $nodeRepository ?? Container::getNodeRepository();
		$this->structureWalkerService = $structureWalkerService ?? Container::getStructureWalkerService();
		$this->logger = $logger ?? Container::getStructureLogger();
	}

	/**
	 * @return bool
	 * @throws \Bitrix\HumanResources\Exception\CreationFailedException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function convert(): bool
	{
		$departmentTree = $this->getDepartmentTreeFromOldStructure();
		$this->disableEvents();
		try
		{
			if (!Config\Storage::instance()->isCompanyStructureConverted(false))
			{
				$this->installFixtures();
			}

			if (empty($departmentTree['DEPARTMENTS']))
			{
				return false;
			}

			foreach ($departmentTree['DEPARTMENTS'] as $department)
			{
				$this->processNode($department);
			}

			while (!empty($this->nodesToComplete))
			{
				$node = array_shift($this->nodesToComplete);
				$this->processNode($node);
			}

			$this->compareNodesToDeleteUnavailable($departmentTree['DEPARTMENTS']);

			$structure = $this->structureRepository->getByXmlId(Structure::DEFAULT_STRUCTURE_XML_ID);
			$rebuildResult = $this->structureWalkerService->rebuildStructure($structure->id);
			if (!$rebuildResult->isSuccess())
			{
				$this->logStructureConvertationFailure(
					reason: $rebuildResult->getErrors()[0]?->getMessage(),
				);

				return false;
			}

			$this->clearOldStructureCache();
			Container::getCacheManager()->cleanDir('');

		}
		catch (ElementNotFoundException)
		{
			$this->logStructureConvertationFailure();

			return false;
		}
		Config\Storage::instance()->setCompanyStructureConverted(true);

		return true;
	}

	private function installFixtures(): void
	{
		try
		{
			\Bitrix\HumanResources\Service\Container::getStructureRepository()->create(
				new \Bitrix\HumanResources\Item\Structure(
					name: \Bitrix\HumanResources\Type\StructureType::COMPANY->value,
					type: \Bitrix\HumanResources\Type\StructureType::COMPANY,
					xmlId: \Bitrix\HumanResources\Item\Structure::DEFAULT_STRUCTURE_XML_ID,
				)
			);

			$roleRepository = \Bitrix\HumanResources\Service\Container::getRoleRepository();
			$roleRepository->create(
				new \Bitrix\HumanResources\Item\Role(
					name: 'HEAD',
					xmlId: \Bitrix\HumanResources\Item\NodeMember::DEFAULT_ROLE_XML_ID['HEAD'],
					entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
					childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::AFFECTING,
					priority: 100,
				),
			);
			$roleRepository->create(
				new \Bitrix\HumanResources\Item\Role(
					name: 'EMPLOYEE',
					xmlId: \Bitrix\HumanResources\Item\NodeMember::DEFAULT_ROLE_XML_ID['EMPLOYEE'],
					entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
					childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::NO_AFFECTION,
					priority: 0,
				),
			);
			self::addDeputyHeadRole();
			self::addTeamHeadRole();
			self::addTeamDeputyHeadRole();
			self::addTeamEmployeeRole();
		}
		catch (\Bitrix\Main\DB\SqlQueryException | CreationFailedException)
		{}
	}

	/**
	 * @param array $oldDepartment
	 *
	 * @return void
	 * @throws \Bitrix\HumanResources\Exception\CreationFailedException
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function processNode(array $oldDepartment): void
	{
		if (empty($oldDepartment))
		{
			return;
		}

		$parentId = $this->getParentId($oldDepartment);
		if ($parentId === null)
		{
			return;
		}

		$node = new Node(
			name: $oldDepartment['NAME'],
			type: NodeEntityType::DEPARTMENT,
			structureId: $this->getCompanyStructureId(),
			parentId: $parentId,
		);

		$foundedNode = $this->nodeRepository->getByAccessCode(
			DepartmentBackwardAccessCode::makeById((int)$oldDepartment['ID']),
		);

		if ($foundedNode)
		{
			if ($foundedNode->parentId !== $node->parentId)
			{
				$foundedNode->parentId = $node->parentId;
				$this->nodeRepository->update($foundedNode);
			}
			$this->newNodeMap[$oldDepartment['ID']] = $foundedNode->id;

			return;
		}

		$newNode = $this->nodeService->insertNode($node, false);

		if (!isset($this->newNodeMap[$oldDepartment['ID']]))
		{
			$this->newNodeMap[$oldDepartment['ID']] = $newNode->id;
		}

		$this->createBackwardAccessCode($newNode, $oldDepartment['ID']);
	}

	private function getDepartmentTreeFromOldStructure(): array
	{
		$this->clearOldStructureCache();
		$intranet = new \ReflectionClass(\CIntranetUtils::class);
		$refProp = $intranet->getProperty('SECTIONS_SETTINGS_CACHE');
		$refProp->setValue(null, []);
		$refProp = $intranet->getProperty('SECTIONS_SETTINGS_WITHOUT_EMPLOYEE_CACHE');
		$refProp->setValue(null, []);

		$info = [];
		$departments = \CIntranetUtils::GetStructureWithoutEmployees(false);
		foreach ($departments['DATA'] as $department)
		{
			$info['DEPARTMENTS'][$department['ID']] = $department;
		}

		return $info;
	}

	/**
	 * @return int|null
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 */
	public function getCompanyStructureId(): ?int
	{
		if (self::$structureId)
		{
			return self::$structureId;
		}

		$structure = $this->structureRepository->getByXmlId(Structure::DEFAULT_STRUCTURE_XML_ID);
		if ($structure)
		{
			self::$structureId = $structure->id;
		}
		else
		{
			throw new ElementNotFoundException('Structure not found');
		}

		return self::$structureId;
	}

	/**
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	private function detectRole(int $head, int $employee): int
	{
		$roleXmlId = $head === $employee ? NodeMember::DEFAULT_ROLE_XML_ID['HEAD']
				: NodeMember::DEFAULT_ROLE_XML_ID['EMPLOYEE'];

		if (isset(self::$roles[$roleXmlId]))
		{
			return self::$roles[$roleXmlId];
		}
		$role = $this->roleRepository->findByXmlId($roleXmlId);

		if (!$role)
		{
			throw new ElementNotFoundException('Role not found');
		}
		self::$roles[$roleXmlId] = $role->id;

		return $role->id;
	}

	/**
	 * @param \Bitrix\HumanResources\Item\Node $newNode
	 * @param int $oldNodeId
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function createBackwardAccessCode(Node $newNode, int $oldNodeId): void
	{
		if ($newNode->accessCode || !$newNode->id)
		{
			return;
		}

		$existed = NodeBackwardAccessCodeTable::query()
			->addSelect('ACCESS_CODE')
			->where('NODE_ID', $newNode->id)
			->setLimit(1)
			->exec()
			->fetch();

		if ($existed)
		{
			$newNode->accessCode = $existed['ACCESS_CODE'];
			return;
		}
		$newNode->accessCode = DepartmentBackwardAccessCode::makeById($oldNodeId);

		$existed = NodeBackwardAccessCodeTable::query()
			->addSelect('ACCESS_CODE')
			->where('ACCESS_CODE', $newNode->accessCode)
			->setLimit(1)
			->exec()
			->fetchObject()
		;

		if ($existed?->getAccessCode())
		{
			$newNode->accessCode = $existed['ACCESS_CODE'];
			$existed
				->setNodeId($newNode->id)
				->save()
			;

			return;
		}

		$nodeBackwardCode = NodeBackwardAccessCodeTable::getEntity()->createObject();
		$nodeBackwardCode
			->setNodeId($newNode->id)
			->setAccessCode($newNode->accessCode)
			->save()
		;
	}

	/**
	 * @return void
	 */
	public function clearOldStructureCache(): void
	{
		$ibDept = \COption::GetOptionInt('intranet', 'iblock_structure', false);
		if ($ibDept <= 0)
			return;

		$cacheDir = '/intranet/structure';

		$obCache = new \CPHPCache();
		$obCache->CleanDir($cacheDir);

		$cacheDir = '/intranet/structure/branches';
		$obCache->CleanDir($cacheDir);
	}

	/**
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 * @throws \Bitrix\Main\ArgumentException
	 */
	private function compareNodesToDeleteUnavailable(array $oldStruct): void
	{
		$newStruct = StructureBackwardAdapter::getStructureWithoutEmployee();

		if (!isset($newStruct['DATA']) || !is_iterable($newStruct['DATA']))
		{
			return;
		}

		foreach ($newStruct['DATA'] as $struct)
		{
			if (!isset($oldStruct[$struct['ID']]))
			{
				$this->logger->write([
					'entityType' => LoggerEntityType::STRUCTURE->name,
					'entityId' => (int)$struct['ID'],
					'message' => 'compareNodesToDeleteUnavailable: not found old structure with ID',
					'userId' => CurrentUser::get()->getId(),
				]);

				return;
			}
		}
	}

	private function getParentId(array $oldDepartment): ?int
	{
		$oldStructParentId = (int) $oldDepartment['IBLOCK_SECTION_ID'] ?? null;
		if ($oldStructParentId === 0)
		{
			return $oldStructParentId;
		}

		$parentId = $this->newNodeMap[$oldStructParentId] ?? null;

		if ($parentId !== null && !isset($this->newNodeMap[$oldStructParentId]))
		{
			$found = null;
			try
			{
				$found = $this->nodeRepository->getByAccessCode(
					DepartmentBackwardAccessCode::makeById($oldStructParentId),
				);
			}
			catch (\Exception)
			{
			}
			if (!$found)
			{
				$this->nodesToComplete[$oldDepartment['ID']] = $oldDepartment;
				return null;
			}

			return $found->id;
		}

		return $parentId;
	}

	private function disableEvents()
	{
		Container::getEventSenderService()->removeEventHandlers(
			self::MODULE_NAME,
			\Bitrix\HumanResources\Enum\EventName::OnNodeAdded->name,
		);
		Container::getEventSenderService()->removeEventHandlers(
			self::MODULE_NAME,
			\Bitrix\HumanResources\Enum\EventName::OnNodeUpdated->name,
		);
		Container::getEventSenderService()->removeEventHandlers(
			self::MODULE_NAME,
			\Bitrix\HumanResources\Enum\EventName::OnMemberAdded->name,
		);
		Container::getEventSenderService()->removeEventHandlers(
			self::MODULE_NAME,
			\Bitrix\HumanResources\Enum\EventName::OnMemberDeleted->name,
		);
	}

	private function logStructureConvertationFailure(?string $reason = ""): void
	{
		$message = 'Failed to convert Structure';
		if (!empty($reason))
		{
			$message .= ": {$reason}";
		}

		$this->logger->write([
			'message' => $message,
			'userId' => CurrentUser::get()->getId(),
		]);
	}

	/**
	 * Transfers at most EMPLOYEE_BATCH employees per run, walking departments by a keyset over node ID
	 * and their employees by a keyset over user ID. A run stops as soon as the employee budget is
	 * spent, so a single huge department costs the same as a page of small ones.
	 *
	 * @param int $limit departments read per run
	 * @param int $fromNodeId keyset cursor: the department to resume in, or the first one after it
	 * @param int $lastUserId keyset cursor over employee ID inside that very department
	 *
	 * @return array{fromNodeId: int, lastUserId: int}|null next run state, or null when the chain is complete
	 * @throws \Bitrix\HumanResources\Exception\CompanyStructureNotFoundException
	 * @throws \Bitrix\HumanResources\Exception\CreationFailedException
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function moveEmployeesToDepartments(int $limit = 20, int $fromNodeId = 0, int $lastUserId = 0): ?array
	{
		$this->disableEvents();

		$structureId = $this->getCompanyStructureId();

		if (!$structureId)
		{
			throw new CompanyStructureNotFoundException();
		}

		$nodes = $this->findDepartmentsFromId($structureId, $fromNodeId, $limit);

		if ($nodes->empty())
		{
			// a chain for departments of a repeated conversion may run beside this one: the transfer is
			// over only when no other chain is queued, and Config\Storage marks it so if both end at once
			if (!self::isTransferAgentQueued(except: self::makeMoveEmployeesAgentName($fromNodeId, $lastUserId)))
			{
				Config\Storage::instance()->setEmployeeTransferred(true);
			}

			return null;
		}

		$budget = self::EMPLOYEE_BATCH;
		$nextFromNodeId = $fromNodeId;

		foreach ($nodes as $node)
		{
			$nodeId = (int)$node->id;

			// the employee cursor belongs to one department: if that one is gone from the structure,
			// the department taking its place in the page starts from its very first employee
			$nodeCursor = $nodeId === $fromNodeId ? $lastUserId : 0;

			$page = $this->moveDepartmentEmployees($node, $nodeCursor, $budget);
			$budget -= $page['fetched'];

			if (!$page['completed'])
			{
				return ['fromNodeId' => $nodeId, 'lastUserId' => $page['lastUserId']];
			}

			$nextFromNodeId = $nodeId + 1;
		}

		return ['fromNodeId' => $nextFromNodeId, 'lastUserId' => 0];
	}

	/**
	 * Transfers one keyset page of a single department, at most $budget employees of it.
	 *
	 * @return array{completed: bool, fetched: int, lastUserId: int} completed tells the department
	 *         has no employees left after this page
	 */
	private function moveDepartmentEmployees(Node $node, int $lastUserId, int $budget): array
	{
		$oldDepartmentId = DepartmentBackwardAccessCode::extractIdFromCode($node->accessCode);
		$oldDepartment = $oldDepartmentId ? $this->departmentGet($oldDepartmentId) : false;

		if (!$oldDepartment || !isset($oldDepartment['ID']))
		{
			return ['completed' => true, 'fetched' => 0, 'lastUserId' => 0];
		}

		$ufHead = (int)($oldDepartment['UF_HEAD'] ?? 0);
		$employees = $this->getDepartmentEmployeesPaged((int)$oldDepartment['ID'], $lastUserId, $budget);

		$fetched = 0;
		$maxId = $lastUserId;

		while ($employee = $employees->Fetch())
		{
			$fetched++;

			$employeeId = (int)($employee['ID'] ?? 0);
			if (!$employeeId)
			{
				continue;
			}

			$maxId = max($maxId, $employeeId);
			$this->moveEmployeeToNode($employeeId, $employee['ACTIVE'] === 'Y', $ufHead, (int)$node->id);
		}

		return [
			'completed' => $fetched < $budget,
			'fetched' => $fetched,
			'lastUserId' => $maxId,
		];
	}

	private function moveEmployeeToNode(int $employeeId, bool $active, int $ufHead, int $nodeId): void
	{
		try
		{
			$nodeMember = new NodeMember(
				entityType: MemberEntityType::USER,
				entityId: $employeeId,
				nodeId: $nodeId,
				active: $active,
				role: $this->detectRole($ufHead, $employeeId),
			);

			$existed = $this->nodeMemberRepository->findByEntityTypeAndEntityIdAndNodeId(
				$nodeMember->entityType,
				$nodeMember->entityId,
				$nodeMember->nodeId,
			);

			if ($existed)
			{
				return;
			}

			$this->nodeMemberRepository->create($nodeMember);
		}
		catch (DuplicateEntryException | SqlQueryException)
		{}
	}

	/**
	 * Seam over the node repository: the walk reads active departments by keyset, uncached.
	 */
	protected function findDepartmentsFromId(int $structureId, int $fromNodeId, int $limit): NodeCollection
	{
		return InternalContainer::getNodeRepository()
			->findDepartmentsFromId($structureId, $fromNodeId, $limit)
		;
	}

	/**
	 * The highest department id of the company structure, 0 while the structure is not created yet.
	 */
	protected function findLastDepartmentId(): int
	{
		try
		{
			$structureId = $this->getCompanyStructureId();
		}
		catch (ElementNotFoundException)
		{
			return 0;
		}

		return InternalContainer::getNodeRepository()->findLastDepartmentId($structureId);
	}

	/**
	 * Fetches a keyset page of department employees ordered by ID ASC, only ID greater than $lastUserId.
	 * Inactive users are included (no ACTIVE filter), matching the former onlyActive='N' semantics.
	 */
	protected function getDepartmentEmployeesPaged(int $departmentId, int $lastUserId, int $batch): \CDBResult
	{
		return \CUser::GetList(
			'ID',
			'ASC',
			[
				'UF_DEPARTMENT' => $departmentId,
				'>ID' => $lastUserId,
			],
			[
				'NAV_PARAMS' => ['nTopCount' => $batch],
				'FIELDS' => ['ID', 'ACTIVE'],
			],
		);
	}

	/**
	 * @param int $limit
	 * @param int $offset
	 *
	 * @return bool
	 * @throws \Bitrix\HumanResources\Exception\CompanyStructureNotFoundException
	 * @throws \Bitrix\HumanResources\Exception\CreationFailedException
	 * @throws \Bitrix\HumanResources\Exception\ElementNotFoundException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function updateInactiveEmployees(int $limit = 20, int $offset = 0): bool
	{
		$this->disableEvents();

		$structureId = $this->getCompanyStructureId();

		if (!$structureId)
		{
			throw new CompanyStructureNotFoundException();
		}

		$nodes = Container::getNodeRepository()->getAllPagedByStructureId($structureId, $limit, $offset);

		if ($nodes->empty())
		{
			return false;
		}
		$employeesToUpdate = [];

		foreach ($nodes as $node)
		{
			// virtual users must be reactivated too: their membership backs app permissions
			$employees = NodeMemberDataBuilder::createWithFilter(
				new NodeMemberFilter(
					entityType: MemberEntityType::USER,
					nodeFilter: new NodeFilter(
						idFilter: IdFilter::fromId($node->id),
						structureId: $node->structureId,
						active: NodeActiveFilter::ALL,
					),
					active: false,
					withVirtualUsers: true,
				),
			)->getAll();


			foreach ($employees as $employee)
			{
				$user = \CUser::GetByID($employee->entityId)->Fetch();

				if ($user['ACTIVE'] === 'Y')
				{
					$employeesToUpdate[$employee->entityId] = $employee->entityId;
				}
			}
		}

		if (!empty($employeesToUpdate))
		{
			Container::getNodeMemberRepository()->setActiveByEntityTypeAndEntityIds(
				MemberEntityType::USER,
				$employeesToUpdate,
				true,
			);
		}

		return true;
	}

	protected function departmentGet(int $departmentId): array | false
	{
		if (Loader::includeModule('iblock') && $departmentId > 0)
		{
			$dbRes = \CIBlockSection::GetList(
				[],
				[
					'ID' => $departmentId,
					'IBLOCK_ID' => self::getDeptIblock(),
				],
				false,
				[
					'ID',
					'UF_HEAD',
				],
			);
			return $dbRes->Fetch();
		}

		return false;
	}

	protected static function getDeptIblock()
	{
		return \COption::GetOptionInt('intranet', 'iblock_structure', 0);
	}

	/**
	 * @return string
	 */
	public static function startDefaultConverting(): string
	{
		$converterScript =
			'Bitrix\HumanResources\Compatibility\Converter\StructureBackwardConverter::startDefaultConverting();';
		try
		{
			$converter = Container::getStructureBackwardConverter();
			$lastDepartmentId = $converter->findLastDepartmentId();

			if (!$converter->convert())
			{
				return $converterScript;
			}

			if (!self::isTransferAgentQueued())
			{
				return self::makeMoveEmployeesAgentName(0, 0);
			}

			// the queued chain may be in its last run already and never see the departments added
			// by this conversion, so they get a transfer of their own
			if ($converter->findLastDepartmentId() > $lastDepartmentId)
			{
				self::addMoveEmployeesAgent($lastDepartmentId + 1, 0);
			}
		}
		catch (\Throwable $e)
		{
			AddMessage2Log($e->getMessage(), self::MODULE_NAME);

			return $converterScript;
		}

		return '';
	}

	/**
	 * Entry point of the chains queued before keyset pagination. Their offset counts pages of nodes
	 * ordered by SORT, while nodes are now walked one by one ordered by ID, so such an offset cannot
	 * be resumed: it would skip nodes for good. The transfer starts over under the new agent name,
	 * unless one is already queued, and this chain stops - re-transferring is idempotent.
	 *
	 * @deprecated use moveEmployeesByKeyset()
	 * @see moveEmployeesByKeyset()
	 */
	public static function moveEmployees(int $limit = 20, int $offset = 0): string
	{
		if (!self::isTransferAgentQueued())
		{
			self::addMoveEmployeesAgent(0, 0);
		}

		return '';
	}

	/**
	 * @param int $fromNodeId keyset cursor over department ID: the department to resume the walk in
	 * @param int $lastUserId keyset cursor over employee ID inside that very department
	 *
	 * @return string
	 */
	public static function moveEmployeesByKeyset(int $fromNodeId = 0, int $lastUserId = 0): string
	{
		try
		{
			$nextState = Container::getStructureBackwardConverter()
				->moveEmployeesToDepartments(fromNodeId: $fromNodeId, lastUserId: $lastUserId);

			if ($nextState !== null)
			{
				self::addMoveEmployeesAgent($nextState['fromNodeId'], $nextState['lastUserId']);

				return '';
			}
		}
		catch (\Throwable $e)
		{
			Container::getStructureLogger()->write([
				'entityType' => LoggerEntityType::STRUCTURE->name,
				'entityId' => 0,
				'message' => $e->getMessage(),
			]);

			return self::makeMoveEmployeesAgentName($fromNodeId, $lastUserId);
		}

		Container::getCacheManager()->cleanDir('');

		return '';
	}

	private static function addMoveEmployeesAgent(int $fromNodeId, int $lastUserId): void
	{
		\CAgent::AddAgent(
			name: self::makeMoveEmployeesAgentName($fromNodeId, $lastUserId),
			module: self::MODULE_NAME,
			interval: 60,
			existError: false,
		);
	}

	/**
	 * Tells whether a transfer chain is already queued. Its agent is renamed on every run, so two
	 * chains would be two differently named records walking the structure in parallel: legacy entry
	 * points check this before starting a chain of their own.
	 *
	 * @param string|null $except name of the agent to disregard: a running step is still queued itself
	 */
	private static function isTransferAgentQueued(?string $except = null): bool
	{
		$agents = \CAgent::GetList(arFilter: ['MODULE_ID' => self::MODULE_NAME]);

		while ($agent = $agents->Fetch())
		{
			if (str_contains($agent['NAME'], 'moveEmployeesByKeyset') && $agent['NAME'] !== $except)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The name keeps the moveEmployees prefix on purpose: Config\Storage tells a running transfer
	 * from a finished one by looking for that substring among the module agents.
	 *
	 * @see \Bitrix\HumanResources\Config\Storage::isCompanyStructureConverted()
	 */
	private static function makeMoveEmployeesAgentName(int $fromNodeId, int $lastUserId): string
	{
		return sprintf('%s::moveEmployeesByKeyset(%d, %d);', self::class, $fromNodeId, $lastUserId);
	}

	/**
	 * @param int $limit
	 * @param int $offset
	 *
	 * @return string
	 */
	public static function checkInactiveEmployees(int $limit = 20, int $offset = 0): string
	{
		try
		{
			if (
				Container::getStructureBackwardConverter()
					->updateInactiveEmployees($limit, $offset)
			)
			{
				$offset += $limit;
				\CAgent::AddAgent(
					name: "Bitrix\\HumanResources\\Compatibility\\Converter\\StructureBackwardConverter::checkInactiveEmployees($limit, $offset);",
					module: self::MODULE_NAME,
					interval: 60,
					existError: false,
				);

				return '';
			}
		}
		catch (\Throwable $e)
		{
			Container::getStructureLogger()->write([
				'entityType' => LoggerEntityType::STRUCTURE->name,
				'entityId' => 0,
				'message' => $e->getMessage(),
			]);

			return "Bitrix\\HumanResources\\Compatibility\\Converter\\StructureBackwardConverter::checkInactiveEmployees($limit, $offset);";
		}

		return '';
	}

	public static function installDeputyHeadRole(): string
	{
		try
		{
			self::addDeputyHeadRole();
		}
		catch (\Bitrix\Main\DB\SqlQueryException | CreationFailedException)
		{
			return 'Bitrix\HumanResources\Compatibility\Converter\StructureBackwardConverter::installDeputyHeadRole();';
		}

		return '';
	}

	private static function addDeputyHeadRole(): void
	{
		$roleRepository = Container::getRoleRepository();
		$role = $roleRepository->findByXmlId(NodeMember::DEFAULT_ROLE_XML_ID['DEPUTY_HEAD']);
		if (!$role)
		{
			$roleRepository->create(
				new \Bitrix\HumanResources\Item\Role(
					name: self::DEPUTY_HEAD_ROLE_NAME,
					xmlId: NodeMember::DEFAULT_ROLE_XML_ID[self::DEPUTY_HEAD_ROLE_NAME],
					entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
					childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::AFFECTING,
					priority: 90,
				),
			);
		}
	}

	public static function installTeamRoles(): string
	{
		try
		{
			self::addTeamHeadRole();
			self::addTeamDeputyHeadRole();
			self::addTeamEmployeeRole();
		}
		catch (\Bitrix\Main\DB\SqlQueryException | CreationFailedException)
		{
			return 'Bitrix\HumanResources\Compatibility\Converter\StructureBackwardConverter::installTeamRoles();';
		}

		return '';
	}

	private static function addTeamHeadRole(): void
	{
		$roleRepository = Container::getRoleRepository();
		$role = $roleRepository->findByXmlId(NodeMember::TEAM_ROLE_XML_ID['TEAM_HEAD']);
		if ($role)
		{
			return;
		}

		$roleRepository->create(
			new Item\Role(
				name: 'TEAM_HEAD',
				xmlId: Item\NodeMember::TEAM_ROLE_XML_ID['TEAM_HEAD'],
				entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
				childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::NO_AFFECTION,
				priority: 50,
			),
		);
	}

	private static function addTeamDeputyHeadRole(): void
	{
		$roleRepository = Container::getRoleRepository();
		$role = $roleRepository->findByXmlId(NodeMember::TEAM_ROLE_XML_ID['TEAM_DEPUTY_HEAD']);
		if ($role)
		{
			return;
		}

		$roleRepository->create(
			new Item\Role(
				name: 'TEAM_DEPUTY_HEAD',
				xmlId: Item\NodeMember::TEAM_ROLE_XML_ID['TEAM_DEPUTY_HEAD'],
				entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
				childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::NO_AFFECTION,
				priority: 40,
			),
		);
	}

	private static function addTeamEmployeeRole(): void
	{
		$roleRepository = Container::getRoleRepository();
		$role = $roleRepository->findByXmlId(NodeMember::TEAM_ROLE_XML_ID['TEAM_EMPLOYEE']);
		if ($role)
		{
			return;
		}

		$roleRepository->create(
			new Item\Role(
				name: 'TEAM_EMPLOYEE',
				xmlId: Item\NodeMember::TEAM_ROLE_XML_ID['TEAM_EMPLOYEE'],
				entityType: \Bitrix\HumanResources\Type\RoleEntityType::MEMBER,
				childAffectionType: \Bitrix\HumanResources\Type\RoleChildAffectionType::NO_AFFECTION,
				priority: 0,
			),
		);
	}

	public function reSyncStructureTree(): void
	{
		$this->disableEvents();

		$structure = Container::getStructureRepository()->getByXmlId(Structure::DEFAULT_STRUCTURE_XML_ID);

		if (!$structure)
		{
			return;
		}

		$oldStructure = \CIntranetUtils::GetStructureWithoutEmployees(false);

		foreach ($oldStructure['DATA'] as $department)
		{
			$parent =
				$this->checkParent(
					$department['IBLOCK_SECTION_ID'],
					$oldStructure,
					$structure
				);

			$node = Container::getNodeRepository()->getByAccessCode(
				DepartmentBackwardAccessCode::makeById((int)$department['ID']),
			);

			if (!$node)
			{
				$node = Container::getNodeService()->insertNode(
					new Node(
						name: $department['NAME'],
						type: NodeEntityType::DEPARTMENT,
						structureId: $structure->id,
						parentId: $parent?->id,
					),
				);
				$this->createBackwardAccessCode($node, (int)$department['ID']);

				continue;
			}

			$node->parentId = $parent?->id;
			$node->name = $department['NAME'];

			try
			{
				Container::getNodeRepository()->update($node);
			}
			catch (\Exception $e)
			{
				Container::getStructureLogger()->write([
					'entityType' => LoggerEntityType::STRUCTURE->name,
					'entityId' => $structure->id,
					'message' => 'Failed to rebuild structure',
					'userId' => CurrentUser::get()->getId(),
				]);
			}
		}

		$rebuildResult = Container::getStructureWalkerService()->rebuildStructure($structure->id);
		if (!$rebuildResult->isSuccess())
		{
			Container::getStructureLogger()->write([
				'entityType' => LoggerEntityType::STRUCTURE->name,
				'entityId' => $structure->id,
				'message' => 'Failed to rebuild structure',
				'userId' => CurrentUser::get()->getId(),
			]);
		}
	}

	/**
	 * @param $oldDepartmentId
	 * @param $oldStructure
	 * @param Structure|null $structure
	 *
	 * @return Node|null
	 * @throws CreationFailedException
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function checkParent($oldDepartmentId, $oldStructure, ?Structure $structure): ?Node
	{
		$parent = Container::getNodeRepository()->getByAccessCode(
			DepartmentBackwardAccessCode::makeById((int)$oldDepartmentId),
		);

		if (!$parent && (int)$oldDepartmentId > 0)
		{
			$ownParentId = $oldStructure['DATA'][$oldDepartmentId]['IBLOCK_SECTION_ID'];
			$ownParent = $this->checkParent(
				$ownParentId,
				$oldStructure,
				$structure,
			);

			$currentDepartment = $oldStructure['DATA'][$oldDepartmentId];
			$parent = Container::getNodeService()->insertNode(
				new Node(
					name: $currentDepartment['NAME'],
					type: NodeEntityType::DEPARTMENT,
					structureId: $structure->id,
					parentId: $ownParent?->id,
				),
			);

			$this->createBackwardAccessCode($parent, (int)$oldDepartmentId);
		}

		return $parent;
	}
}
