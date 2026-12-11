<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Infrastructure\Controller;

use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\JsonController;
use Bitrix\Mobile\Internal\Dismiss\Command\DismissCommand;
use Bitrix\Mobile\Internal\Dismiss\Command\DismissCommandHandler;
use Bitrix\Mobile\Internal\Dismiss\Provider\DismissProvider;

final class Dismiss extends JsonController
{
	/**
	 * No action reads or writes the session, so none holds its lock while it works.
	 *
	 * @return array<string, array{'+prefilters': list<CloseSession>}>
	 */
	public function configureActions(): array
	{
		$config = [];
		foreach (['getList', 'dismiss'] as $action)
		{
			$config[$action] = ['+prefilters' => [new CloseSession()]];
		}

		return $config;
	}

	/**
	 * Only the codes closed at the moment of the server. An empty list of terms reaches the client
	 * as [] and not as {}: the client accepts both.
	 *
	 * @restMethod mobile.v2.Dismiss.getList
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}
	 */
	public function getListAction(DismissProvider $provider): array
	{
		return $provider->getDismissedState($this->getUserId());
	}

	/**
	 * @restMethod mobile.v2.Dismiss.dismiss
	 * @param int|null $until the moment the closure ends, Unix seconds; null closes the code for good
	 * @return array{codes: string[], until: array<array-key, int>, revision: int}|null the state after
	 * the write, or null with DISMISS_CODE_INVALID, DISMISS_UNTIL_INVALID or DISMISS_FAILED
	 */
	public function dismissAction(string $code, DismissCommandHandler $handler, ?int $until = null): ?array
	{
		$result = (new DismissCommand($this->getUserId(), $code, $handler, $until))->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		/** @var array{codes: string[], until: array<array-key, int>, revision: int} $state */
		$state = $result->getData();

		return $state;
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
