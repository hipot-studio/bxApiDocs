<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\McpToken\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\Restriction;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\Rest\SignedUserAccessGate;
use Bitrix\Main\Loader;

/**
 * Separates two independent MCP entry-point decisions:
 *
 * - a box rollout may open the MCP page even in a cloud-restricted region;
 * - a local bearer-token capability additionally requires a signed intranet employee.
 *
 * Remote MCP manager permissions intentionally do not participate in either decision.
 */
class McpEntryPointAccess
{
	public function __construct(
		private readonly ?Feature $feature = null,
		private readonly ?SignedUserAccessGate $accessGate = null,
	)
	{
	}

	/**
	 * The two installations answer by their own policy: a box by the rollout flag, the cloud by the
	 * regional Restriction. Every user-level check remains at its own boundary.
	 */
	public function canOpenMcpPage(): bool
	{
		return $this->isBox()
			? $this->getFeature()->isBoxMcpServerAvailable()
			: $this->isCloudRegionAvailable();
	}

	/**
	 * The section, its list and the navigation into it are not closed by the administrator switch:
	 * an issued connection stays visible and revocable while the server is stopped.
	 */
	public function canUseLocalTokens(int $userId): bool
	{
		return $this->getFeature()->isBoxMcpServerAvailable() && $this->isAdmittedIntranetUser($userId);
	}

	/** Issuing additionally needs the administrator switch and the creators audience. */
	public function canIssueLocalTokens(int $userId): bool
	{
		return $this->getFeature()->isBoxMcpServerEnabled()
			&& $this->isAdmittedIntranetUser($userId)
			&& $this->isTokenCreator($userId);
	}

	protected function isTokenCreator(int $userId): bool
	{
		return RemoteMcpFeature::getInstance()->isTokenCreator($userId);
	}

	public function isAdmittedIntranetUser(int $userId): bool
	{
		return $userId > 0
			&& $this->getAccessGate()->canAuthorize($userId)
			&& Loader::includeModule('intranet')
			&& \Bitrix\Intranet\Util::isIntranetUser($userId);
	}

	protected function isBox(): bool
	{
		return PortalDetails::isBox();
	}

	protected function isCloudRegionAvailable(): bool
	{
		return Restriction::getInstance()->isAvailable();
	}

	private function getFeature(): Feature
	{
		return $this->feature ?? Feature::getInstance();
	}

	private function getAccessGate(): SignedUserAccessGate
	{
		return $this->accessGate ?? new SignedUserAccessGate();
	}
}
