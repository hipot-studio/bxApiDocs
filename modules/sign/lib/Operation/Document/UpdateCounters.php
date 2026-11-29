<?php

namespace Bitrix\Sign\Operation\Document;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Sign\Contract\Operation;
use Bitrix\Sign\Item\Document;
use Bitrix\Sign\Item\MemberCollection;
use Bitrix\Sign\Operation\UpdateUserCounter;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Type\CounterType;

final class UpdateCounters implements Operation
{
	private readonly MemberService $memberService;

	/**
	 * @param MemberCollection|null $members members of the document, when the caller already has them
	 *     loaded; omitting them makes the operation read the document members itself.
	 */
	public function __construct(
		private readonly CounterType $counterType,
		private readonly Document $document,
		private readonly ?MemberCollection $members = null,
	)
	{
		$this->memberService = Container::instance()->getMemberService();
	}

	public function launch(): Main\Result
	{
		$result = new Result();
		if ($this->document->id === null)
		{
			return $result->addError(new Error('Document id is empty.'));
		}

		$userIds = $this->memberService->getUserIdsByDocumentAffectingCounter($this->document, $this->members);

		foreach ($userIds as $userId)
		{
			$updateUserCountersResult = (new UpdateUserCounter(
				$userId,
				$this->counterType,
			))->launch();

			if (!$updateUserCountersResult->isSuccess())
			{
				return $updateUserCountersResult;
			}
		}

		return $result;
	}
}