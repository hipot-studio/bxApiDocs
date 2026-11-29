<?php

namespace Bitrix\Sign\Service\Sign\Protocol;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Sign\Access\AccessController;
use Bitrix\Sign\Access\AccessController\AccessControllerFactory;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Item;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Ui\Protocol\ProtocolEntryPoint;

/**
 * Which documents offer the signing protocol in wave 1.
 *
 * Wave 1 has no portal-side member snapshot gate: the safe holds requisites, and an empty
 * answer is shown as a dash (ERR-004), not as a missing protocol.
 */
class ProtocolAvailabilityService
{
	/** @var array<int, AccessController|null> */
	private array $accessControllers = [];

	public function __construct(
		private readonly AccessControllerFactory $accessControllerFactory,
	)
	{
	}

	public function isOfferedForDocument(Item\Document $document): bool
	{
		return Feature::instance()->isSigningProtocolEnabled()
			&& DocumentScenario::isB2eScenarioByDocument($document)
			&& ($document->id ?? 0) > 0
			&& !DocumentStatus::isEditableByDocument($document)
			&& $this->canCurrentUserReadProtocol($document)
		;
	}

	public function isAvailableForDocument(Item\Document $document): bool
	{
		return $this->isOfferedForDocument($document);
	}

	/**
	 * Decides on documents the caller has already loaded, so a page of rows costs no read of its documents.
	 *
	 * @return array<int, array{offered: bool, available: bool, url: ?string}>
	 */
	public function listAvailabilityByDocuments(Item\DocumentCollection $documents): array
	{
		$siteId = defined('SITE_ID') ? (string)SITE_ID : 's1';

		$result = [];
		foreach ($documents as $document)
		{
			$documentId = (int)$document->id;
			if ($documentId < 1)
			{
				continue;
			}

			$offered = $this->isOfferedForDocument($document);
			$result[$documentId] = [
				'offered' => $offered,
				'available' => $offered,
				'url' => $offered ? ProtocolEntryPoint::getPrintUrl($documentId, $siteId) : null,
			];
		}

		return $result;
	}

	private function canCurrentUserReadProtocol(Item\Document $document): bool
	{
		$userId = (int)CurrentUser::get()->getId();
		if ($userId < 1)
		{
			return false;
		}

		$accessController = $this->accessControllers[$userId]
			??= $this->accessControllerFactory->createByUserId($userId)
		;

		return $accessController !== null
			&& $accessController->checkByItem(ActionDictionary::ACTION_B2E_SIGNING_PROTOCOL_READ, $document)
		;
	}
}
