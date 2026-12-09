<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider;

use Bitrix\Bizproc\Internal\Entity\Debugger\Collections\DebugTraceCollection;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugSession;
use Bitrix\Bizproc\Internal\Entity\Debugger\DebugTrace;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugTraceRepository;
use Bitrix\Bizproc\Internal\Repository\Debugger\DebugTraceRepositoryInterface;
use Bitrix\Bizproc\Internal\Service\Debugger\DebugSessionService;
use Bitrix\Bizproc\Public\Provider\Params\DebugTrace\DebugTraceFilter;
use Bitrix\Bizproc\Public\Provider\Params\DebugTrace\DebugTraceSelect;
use Bitrix\Bizproc\Public\Provider\Params\DebugTrace\DebugTraceSort;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\Provider\Params\GridParams;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Main\SystemException;

class DebugTraceProvider
{
	private readonly DebugTraceRepositoryInterface $repository;

	public function __construct()
	{
		$this->repository = new DebugTraceRepository();
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getById(int $id): ?DebugTrace
	{
		return $this->repository->first($id);
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getList(GridParams $gridParams): DebugTraceCollection
	{
		return $this->repository->getList(
			$gridParams->getLimit(),
			$gridParams->getOffset(),
			$gridParams->filter,
			$gridParams->getSort(),
			$gridParams->getSelect(),
		);
	}

	/**
	 * A page of the journal of one session as its reader is given it. The rows of a protected test run are cut out
	 * of the sources its projection keeps before the page, so the dropped rows never make it short, and go out
	 * through that projection under the snapshot of the launched version. The caller has checked the right to read
	 * the session.
	 *
	 * @param int|null $afterId a cursor: the rows after it in the order of id instead of the page of the pager
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public function getSessionPage(DebugSession $session, Pager $pager, ?int $afterId = null): DebugTraceCollection
	{
		$filter = ['DEBUG_SESSION_ID' => (int)$session->getId()];
		$isProtected = $session->usesTestRunSideEffectsPolicy();
		if ($isProtected)
		{
			$filter['SOURCES'] = DebugSessionService::getTestRunTraceSources();
		}
		// the timestamp keeps a tenth of a millisecond: traces written closer than that are told apart by id
		$sort = ['TIMESTAMP' => 'ASC', 'ID' => 'ASC'];
		if ($afterId !== null)
		{
			$filter['>ID'] = $afterId;
			// a cursor by id has to be read in the order of id, or rows are lost on a page border
			$sort = ['ID' => 'ASC'];
		}

		$traces = $this->getList(new GridParams(
			pager: $pager,
			filter: new DebugTraceFilter($filter),
			sort: new DebugTraceSort($sort),
			select: new DebugTraceSelect(['ID', 'KEY', 'TYPE', 'MESSAGE', 'DATA', 'CONTEXT', 'TIMESTAMP']),
		));

		if (!$isProtected)
		{
			return $traces;
		}

		return DebugSessionService::sanitizeTestRunTraces($traces, (new TestRunNodeSnapshotProvider())->find($session));
	}
}
