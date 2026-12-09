<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Repository\Debugger\TestRunNodeSnapshotRepository;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;

/**
 * The private snapshot of the version a protected test run was started on. The caller has checked the right to read
 * the session: the snapshot is read under the very rights its trace is read with.
 */
class TestRunNodeSnapshotProvider
{
	private readonly TestRunNodeSnapshotRepository $repository;

	public function __construct()
	{
		$this->repository = new TestRunNodeSnapshotRepository();
	}

	/** The snapshot of a protected session; a session of another policy or older than the snapshot has none. */
	public function find(DebugSession $session): ?array
	{
		return $session->usesTestRunSideEffectsPolicy() ? $this->repository->find((int)$session->getId()) : null;
	}

	/**
	 * What the editor is given: the version of the run, the labels and the blocks. With $withCurrentVersion it
	 * also tells the fingerprint of the draft as it is now, while it is still the draft and the revision of the run.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getProjection(DebugSession $session, bool $withCurrentVersion): ?array
	{
		$snapshot = $this->find($session);
		if ($snapshot === null)
		{
			return null;
		}

		$projection = TestRunNodeSnapshotRepository::publicProjection($snapshot);
		if ($withCurrentVersion)
		{
			$projection['currentTemplateFingerprint'] = $this->findCurrentFingerprint($snapshot, $session);
		}

		return $projection;
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private function findCurrentFingerprint(array $snapshot, DebugSession $session): ?string
	{
		$draft = WorkflowTemplateDraftTable::getById((int)$snapshot['draftId'])->fetch();
		if (
			$draft === false
			|| (int)$draft['TEMPLATE_ID'] !== (int)$session->getTemplateId()
			|| (int)$draft['REVISION'] !== (int)$snapshot['draftRevision']
			|| !is_array($draft['TEMPLATE_DATA'])
		)
		{
			return null;
		}

		return TestRunNodeSnapshotRepository::fingerprint($draft['TEMPLATE_DATA']);
	}
}
