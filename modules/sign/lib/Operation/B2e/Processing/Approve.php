<?php

namespace Bitrix\Sign\Operation\B2e\Processing;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\MobileService;

/**
 * The decision of the representative to approve a document an employee has sent. The company signs
 * nothing here, so accepting the review of the last party is the whole of the decision and the
 * document ends with it.
 *
 * Whose decision it is and whether its turn has come the caller answers for.
 *
 * @see \Bitrix\Sign\Controllers\V1\B2e\Document\Processing::approveAction()
 * @see \Bitrix\Sign\Service\Sign\MemberService::getProcessingRepresentative() the member taken here
 */
final class Approve implements Contract\Operation
{
	private readonly MobileService $mobileService;

	public function __construct(
		private readonly Item\Document $document,
		private readonly Item\Member $representative,
		?MobileService $mobileService = null,
	)
	{
		$this->mobileService = $mobileService ?? Container::instance()->getMobileService();
	}

	/**
	 * The portal has one route to the acceptance of a review and the web grid of the bulk actions
	 * already goes by it, so a second entrance of its own is not opened here. A repeat the caller did
	 * not catch is answered by the signing service with `ALREADY_DONE`.
	 */
	public function launch(): Main\Result
	{
		return $this->mobileService->acceptReviewByMember($this->representative, $this->document);
	}
}
