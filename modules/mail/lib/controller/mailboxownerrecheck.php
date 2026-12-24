<?php

declare(strict_types=1);

namespace Bitrix\Mail\Controller;

use Bitrix\Mail\Integration\MailService\OwnerRecheck;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Result;

final class MailboxOwnerRecheck extends Controller
{
	protected function getDefaultPreFilters(): array
	{
		return [
			new ActionFilter\Authentication(),
			new ActionFilter\Scope(ActionFilter\Scope::AJAX),
			new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
			new ActionFilter\Csrf(),
		];
	}

	public function statusAction(array $mailboxIds): ?array
	{
		return $this->respond((new OwnerRecheck())->getForMailboxes($mailboxIds, (int)CurrentUser::get()->getId()));
	}

	public function recheckAction(int $mailboxId, string $stopToken): ?array
	{
		return $this->respond((new OwnerRecheck())->recheck($mailboxId, $stopToken, (int)CurrentUser::get()->getId()));
	}

	private function respond(Result $result): ?array
	{
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}
}
