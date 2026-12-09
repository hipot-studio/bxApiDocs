<?php

use Bitrix\Bizproc;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;

/**
* Workflow persistence service.
*/
class CBPWorkflowPersister
{
	protected $serviceInstanceId = "";
	protected $ownershipDelta = 300;
	protected $useGZipCompression = false;

	private static $instance;

	private ?int $lastDeletedCount = null;

	/** @var WeakMap<CBPActivity, string|false> root => origin of its marker against loops, false - no marker */
	private WeakMap $processControlGuardOrigins;

	public function __clone()
	{
		trigger_error('Clone in not allowed.', E_USER_ERROR);
	}

	protected function __construct()
	{
		$this->serviceInstanceId = uniqid("", true);
		$this->useGZipCompression = \CBPWorkflowTemplateLoader::useGZipCompression();
		$this->processControlGuardOrigins = new WeakMap();
	}

	/**
	 * @return self
	 */
	public static function getPersister()
	{
		if (!isset(self::$instance))
		{
			$c = __CLASS__;
			self::$instance = new $c;
		}

		return self::$instance;
	}

	private function retrieveWorkflow($instanceId, $silent = false)
	{
		$instanceId = (string)$instanceId;

		if ($silent)
		{
			$row = $this->readInstance($instanceId, ['WORKFLOW', 'WORKFLOW_RO']);
			if ($row === null)
			{
				throw new Exception(GetMessage('BPCGWP_INVALID_WF'), \CBPRuntime::EXCEPTION_CODE_INSTANCE_NOT_FOUND);
			}

			return [$row['WORKFLOW'], $row['WORKFLOW_RO']];
		}

		if (!$this->lock($instanceId))
		{
			throw new Exception(GetMessage('BPCGWP_WF_LOCKED'), \CBPRuntime::EXCEPTION_CODE_INSTANCE_LOCKED);
		}

		$affected = WorkflowInstanceTable::updateByFilter(
			$this->getOwnershipFilter($instanceId),
			[
				'OWNER_ID' => $this->serviceInstanceId,
				'OWNED_UNTIL' => Main\Type\DateTime::createFromTimestamp($this->getOwnershipTimeout()),
			]
		);
		$row = $this->readInstance($instanceId, ['WORKFLOW', 'WORKFLOW_RO', 'OWNER_ID']);

		$this->unlock($instanceId);

		if ($row === null)
		{
			throw new Exception(GetMessage('BPCGWP_INVALID_WF'), \CBPRuntime::EXCEPTION_CODE_INSTANCE_NOT_FOUND);
		}

		// MySQL counts no row when the values written are the stored ones, so the owner tells the rest
		if ($affected <= 0 && $row['OWNER_ID'] !== $this->serviceInstanceId)
		{
			throw new Exception(GetMessage('BPCGWP_WF_LOCKED'), \CBPRuntime::EXCEPTION_CODE_INSTANCE_LOCKED);
		}

		return [$row['WORKFLOW'], $row['WORKFLOW_RO']];
	}

	/**
	 * The row is free or already belongs to this persister; the lease is not looked at.
	 */
	private function getOwnershipFilter(string $workflowId): ConditionTree
	{
		return Query::filter()
			->where('ID', $workflowId)
			->where(
				Query::filter()
					->logic('or')
					->whereNull('OWNER_ID')
					->where('OWNER_ID', $this->serviceInstanceId)
			)
		;
	}

	private function readInstance(string $workflowId, array $fields): ?array
	{
		$row = WorkflowInstanceTable::query()
			->setSelect($fields)
			->where('ID', $workflowId)
			->setLimit(1)
			->fetch()
		;

		return $row ?: null;
	}

	protected function insertWorkflow($id, $buffer, $status, $bUnlocked, array $creationData = [])
	{
		$id = (string)$id;

		if ($status == CBPWorkflowStatus::Completed || $status == CBPWorkflowStatus::Terminated)
		{
			$this->lastDeletedCount = WorkflowInstanceTable::deleteByFilterAndCount(['=ID' => $id]);

			return;
		}

		$ownerId = $bUnlocked ? null : $this->serviceInstanceId;
		$ownedUntil = $bUnlocked ? null : Main\Type\DateTime::createFromTimestamp($this->getOwnershipTimeout());

		$filter = $this->getOwnershipFilter($id);
		$data = [
			'WORKFLOW' => $buffer,
			'STATUS' => (int)$status,
			'MODIFIED' => new Main\Type\DateTime(),
			'OWNER_ID' => $ownerId,
			'OWNED_UNTIL' => $ownedUntil,
		];

		if ($creationData && $this->readInstance($id, ['ID']) === null)
		{
			$this->addInstance($id, $buffer, (int)$status, $ownerId, $ownedUntil, $creationData);

			return;
		}

		$affected = WorkflowInstanceTable::updateByFilter($filter, $data);
		if ($affected <= 0)
		{
			$row = $this->readInstanceOwner($id);
			// the owner may have let the row go between the write and the read: one more try, no loop
			if ($row !== null && $row['OWNER_ID'] === null && !$this->holdsWrite($row, $data))
			{
				$affected = WorkflowInstanceTable::updateByFilter($filter, $data);
				if ($affected <= 0)
				{
					$row = $this->readInstanceOwner($id);
				}
			}
		}

		if ($affected <= 0)
		{
			if ($row === null)
			{
				if ($creationData)
				{
					$this->addInstance($id, $buffer, (int)$status, $ownerId, $ownedUntil, $creationData);
				}

				return;
			}

			// MySQL counts no row when the values written are the stored ones: a free row has to hold them
			$isOwn = $row['OWNER_ID'] === $this->serviceInstanceId;
			if (!$isOwn && ($row['OWNER_ID'] !== null || !$this->holdsWrite($row, $data)))
			{
				throw new Exception(GetMessage('BPCGWP_WF_LOCKED'), \CBPRuntime::EXCEPTION_CODE_INSTANCE_LOCKED);
			}
		}

		if ($bUnlocked)
		{
			$this->unlock($id, false);
		}
	}

	/**
	 * @internal test seam: the read after a missed conditional write, owner and stored content in one query
	 */
	protected function readInstanceOwner(string $workflowId): ?array
	{
		return $this->readInstance($workflowId, ['OWNER_ID', 'STATUS', 'WORKFLOW']);
	}

	private function holdsWrite(array $row, array $data): bool
	{
		return
			(int)$row['STATUS'] === (int)$data['STATUS']
			&& is_string($row['WORKFLOW'])
			&& $row['WORKFLOW'] === (string)$data['WORKFLOW']
		;
	}

	private function addInstance(
		string $id,
		$buffer,
		int $status,
		?string $ownerId,
		?Main\Type\DateTime $ownedUntil,
		array $creationData
	): void
	{
		// before the instance: a marked instance never goes without its row, while a row a failed hit
		// leaves without an instance concerns no stored run and goes with the cleanup of removed runs
		$guardOrigin = (string)($creationData['PROCESS_CONTROL_GUARD_ORIGIN'] ?? '');
		if ($guardOrigin !== '')
		{
			(new Bizproc\Internal\Service\ProcessControl\LoopGuard())->storeMarker($id, $guardOrigin);
		}

		$nowTime = new Main\Type\DateTime();

		$result = WorkflowInstanceTable::add([
			'ID' => $id,
			'WORKFLOW' => $buffer,
			'WORKFLOW_RO' => $creationData['RO'] ?? null,
			'STATUS' => $status,
			'MODIFIED' => $nowTime,
			'OWNER_ID' => $ownerId,
			'OWNED_UNTIL' => $ownedUntil,
			'MODULE_ID' => $creationData['MODULE_ID'] ?? '',
			'ENTITY' => $creationData['ENTITY'] ?? '',
			'DOCUMENT_ID' => $creationData['DOCUMENT_ID'] ?? '',
			'WORKFLOW_TEMPLATE_ID' => (int)($creationData['WORKFLOW_TEMPLATE_ID'] ?? 0),
			'STARTED' => $nowTime,
			'STARTED_BY' => (int)($creationData['STARTED_BY'] ?? 0),
			'STARTED_EVENT_TYPE' => (int)($creationData['STARTED_EVENT_TYPE'] ?? 0),
		]);

		if (!$result->isSuccess())
		{
			throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
		}
	}

	protected function getOwnershipTimeout()
	{
		return time() + $this->ownershipDelta;
	}

	public function loadWorkflow($instanceId, $silent = false)
	{
		[$state, $ro] = $this->RetrieveWorkflow($instanceId, $silent);

		if ($state)
		{
			return $this->RestoreFromSerializedForm($state, $ro);
		}

		throw new Bizproc\Exception\EmptyWorkflowInstanceException('WorkflowNotFound');
	}

	protected function restoreFromSerializedForm($buffer, $ro)
	{
		if ($this->useGZipCompression)
		{
			$buffer = gzuncompress($buffer);
			$ro = $ro ? gzuncompress($ro) : null;
		}

		if ($buffer == '')
		{
			throw new Bizproc\Exception\EmptyWorkflowInstanceException('EmptyWorkflowInstance');
		}

		/** @var CBPCompositeActivity $activity */
		$activity = CBPActivity::Load($buffer);

		if ($ro)
		{
			$ro = Main\Web\Json::decode($ro);
			if (is_array($ro))
			{
				$activity->setReadOnlyData($ro);
			}
		}

		return $activity;
	}

	/**
	 * How many instances the last save of a finished run removed: 1 - this save removed the stored run, 0 - another
	 * hit had removed it before. Null - the last save removed nothing (the run is not finished).
	 *
	 * @internal for {@see CBPWorkflow} only
	 */
	public function getLastDeletedCount(): ?int
	{
		return $this->lastDeletedCount;
	}

	public function saveWorkflow(CBPActivity $rootActivity, $bUnlocked)
	{
		$this->lastDeletedCount = null;

		// read before pullReadOnlyData(): the mark of the start surface lives in the read only data of the
		// root, and pulling it leaves nothing to tell a manual start from an automatic one
		$statusBeforeSave = (int)$rootActivity->GetWorkflowStatus();
		$manualStartSurface = $rootActivity->getRawPropertyValue(\CBPDocument::PARAM_MANUAL_START_SURFACE);
		if (array_key_exists(\CBPDocument::PARAM_MANUAL_START_SURFACE, $rootActivity->getPropertiesTypes()))
		{
			$manualStartSurface = null;
		}

		$workflowId = (string)$rootActivity->GetWorkflowInstanceId();
		$templateId = (int)$rootActivity->GetWorkflowTemplateId();
		$guardOrigin = $this->findProcessControlGuardOrigin($rootActivity);

		$creationData = [];
		if ($rootActivity->workflow->isNew())
		{
			$dt = $rootActivity->GetDocumentId();
			$creationData['MODULE_ID'] = $dt[0];
			$creationData['ENTITY'] = $dt[1];
			$creationData['DOCUMENT_ID'] = $dt[2];
			$creationData['WORKFLOW_TEMPLATE_ID'] = $rootActivity->GetWorkflowTemplateId();
			$creationData['STARTED_EVENT_TYPE'] = $rootActivity->getDocumentEventType();

			$startedBy = $rootActivity->{\CBPDocument::PARAM_TAGRET_USER};
			if ($startedBy)
			{
				$creationData['STARTED_BY'] = \CBPHelper::StripUserPrefix($startedBy);
			}
			if ($guardOrigin !== null)
			{
				$creationData['PROCESS_CONTROL_GUARD_ORIGIN'] = $guardOrigin;
			}
			/** @var CBPCompositeActivity $rootActivity */
			$creationData['RO'] = $this->getJsonCompressed($rootActivity->pullReadOnlyData());
		}
		else
		{
			/** @var CBPCompositeActivity $rootActivity */
			$rootActivity->pullReadOnlyData();
		}

		$workflowStatus = $rootActivity->GetWorkflowStatus();

		if ($rootActivity->workflow->isAbandoned())
		{
			$workflowStatus = CBPWorkflowStatus::Completed;
		}

		$buffer = "";
		if (($workflowStatus != CBPWorkflowStatus::Completed) && ($workflowStatus != CBPWorkflowStatus::Terminated))
		{
			$buffer = $this->GetSerializedForm($rootActivity);
		}
		elseif ($this->isLastValuesCapturable($rootActivity))
		{
			// the last point where the runtime tree is still alive: insertWorkflow deletes the instance
			(new Bizproc\Internal\Service\LastValues\CaptureService())->capture($rootActivity, (int)$workflowStatus);
		}

		$this->InsertWorkflow($rootActivity->GetWorkflowInstanceId(), $buffer, $workflowStatus, $bUnlocked, $creationData);

		$isFinalSave =
			$workflowStatus == CBPWorkflowStatus::Completed
			|| $workflowStatus == CBPWorkflowStatus::Terminated
		;
		if ($isFinalSave && $guardOrigin !== null)
		{
			(new Bizproc\Internal\Service\ProcessControl\LoopGuard())->dropMarker($workflowId);
		}

		// after the standard save and never before it: a completion the persister failed to store is no
		// completion at all. The status of an abandoned run was substituted above, so the one read on entry
		// is what tells a run that really finished; the rest of the predicate is the same as for the values
		if ($statusBeforeSave === CBPWorkflowStatus::Completed && $this->isLastValuesCapturable($rootActivity))
		{
			(new Bizproc\Internal\Service\StartStat\SuccessfulManualStartCounter())->record(
				$templateId,
				$workflowId,
				$manualStartSurface,
				new Main\Type\DateTime(),
			);
		}

		if ($statusBeforeSave === CBPWorkflowStatus::Completed && !$rootActivity->workflow->isAbandoned())
		{
			Bizproc\Internal\Service\TestRun\ActivityDecisionApplicator::saveCapturedOutputs($rootActivity);
		}
	}

	/**
	 * The first save of a hit pulls the raw properties out of the root, so the origin is found once per root,
	 * while they are still there, and kept for the later saves of the same root.
	 */
	private function findProcessControlGuardOrigin(CBPActivity $rootActivity): ?string
	{
		$this->processControlGuardOrigins[$rootActivity] ??=
			(new Bizproc\Internal\Service\ProcessControl\LoopGuard())->getStoredOriginWorkflowId($rootActivity)
			?? false
		;
		$origin = $this->processControlGuardOrigins[$rootActivity];

		return $origin === false ? null : $origin;
	}

	/**
	 * Only a run the template really went through to its own end carries the last values of that template.
	 * An abandoned run is a run of a document being deleted: its status is substituted above to close the
	 * instance, but nothing has finished. A debug run and a test run go by the same template as the
	 * production one and would overwrite its values with the ones the developer was stepping through or
	 * typed into the form of the trigger.
	 */
	private function isLastValuesCapturable(CBPActivity $rootActivity): bool
	{
		return
			!$rootActivity->workflow->isAbandoned()
			&& !$rootActivity->workflow->isDebug()
			&& $rootActivity->getTestRunContext() === null
		;
	}

	protected function getSerializedForm(CBPActivity $rootActivity)
	{
		$buffer = $rootActivity->Save();

		if ($this->useGZipCompression)
			$buffer = gzcompress($buffer, 9);
		return $buffer;
	}

	private function getJsonCompressed($data): string
	{
		$buffer = Main\Web\Json::encode($data);

		if ($this->useGZipCompression)
		{
			$buffer = gzcompress($buffer, 9);
		}
		return $buffer;
	}

	public function unlockWorkflow(CBPActivity $rootActivity)
	{
		if ($rootActivity == null)
			throw new Exception("rootActivity");

		$helper = WorkflowInstanceTable::getEntity()->getConnection()->getSqlHelper();
		// the lease is compared with the clock of the database, as it always was here
		$now = new SqlExpression($helper->getCurrentDateTimeFunction());

		WorkflowInstanceTable::updateByFilter(
			Query::filter()
				->where('ID', (string)$rootActivity->GetWorkflowInstanceId())
				->where(
					Query::filter()
						->logic('or')
						->where(
							Query::filter()
								->where('OWNER_ID', $this->serviceInstanceId)
								->where('OWNED_UNTIL', '>=', $now)
						)
						->whereNull('OWNER_ID')
						->where(
							Query::filter()
								->whereNotNull('OWNER_ID')
								->where('OWNED_UNTIL', '<', $now)
						)
				),
			['OWNER_ID' => null, 'OWNED_UNTIL' => null]
		);
	}

	/**
	 * @deprecated Ownership is an ORM filter now, the method takes no part in it.
	 */
	protected function getLockerQueryCondition()
	{
		$helper = Main\Application::getConnection()->getSqlHelper();

		return "(OWNER_ID IS NULL OR OWNER_ID = '" . $helper->forSql($this->serviceInstanceId) . "')";
	}

	private function lock(string $workflowId): bool
	{
		if (!$this->useDbLock())
		{
			return true;
		}

		return $this->lockDb($workflowId);
	}

	private function unlock(string $workflowId, bool $active = true): bool
	{
		if (!$this->useDbLock())
		{
			return true;
		}

		if ($active && $this->shouldHoldLock())
		{
			return true;
		}

		return $this->lockDb($workflowId, true);
	}

	private function useDbLock()
	{
		static $use;

		if ($use === null)
		{
			$use = (Main\Config\Option::get('bizproc', 'workflow_dblock', 'Y') === 'Y');
		}

		return $use;
	}

	private function shouldHoldLock()
	{
		static $should;

		if ($should === null)
		{
			$should = (Main\Config\Option::get('bizproc', 'workflow_dblock_hold', 'N') === 'Y');
		}

		return $should;
	}

	private function lockDb(string $workflowId, bool $release = false): bool
	{
		$name = 'bizproc_' . $workflowId;
		$connection = Main\Application::getInstance()->getConnection();

		if ($release)
		{
			return $connection->unlock($name);
		}

		return $connection->lock($name);
	}
}
