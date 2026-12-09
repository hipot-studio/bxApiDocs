<?php
declare(strict_types=1);

namespace Bitrix\Landing\Copilot\Connector\AI;

use Bitrix\Main;

final class CreateAiSiteText implements IConnector, UserAwareConnectorInterface, QuotaAwareConnectorInterface
{
	private Text $connector;

	public function __construct()
	{
		$this->connector = new Text();
	}

	public function request(Prompt $prompt): Main\Result
	{
		return $this->connector->request($prompt);
	}

	/**
	 * @inheritdoc
	 */
	public function setUserId(int $userId): void
	{
		$this->connector->setUserId($userId);
	}

	public function markLandingAgentRequest(): void
	{
		$this->connector->markLandingAgentRequest();
	}

	public function usesExternalQuota(): bool
	{
		return $this->connector->usesExternalQuota();
	}
}
