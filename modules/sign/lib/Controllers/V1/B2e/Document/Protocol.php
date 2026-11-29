<?php

namespace Bitrix\Sign\Controllers\V1\B2e\Document;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Access\ActionDictionary;
use Bitrix\Sign\Attribute\ActionAccess;
use Bitrix\Sign\Config\Feature;
use Bitrix\Sign\Engine\Controller;
use Bitrix\Sign\Item\Protocol\ProtocolCursor;
use Bitrix\Sign\Item\Protocol\ProtocolReadOptions;
use Bitrix\Sign\Type\Access\AccessibleItemType;

final class Protocol extends Controller
{
	#[ActionAccess(
		permission: ActionDictionary::ACTION_B2E_SIGNING_PROTOCOL_READ,
		itemType: AccessibleItemType::DOCUMENT,
		itemIdOrUidRequestKey: 'documentId',
	)]
	public function getAction(int $documentId, ?string $cursor = null, int $limit = ProtocolReadOptions::DEFAULT_LIMIT): ?array
	{
		// personal data of every member: a shared proxy must not hand the answer to the next reader
		Main\Context::getCurrent()->getResponse()->addHeader('Cache-Control', 'no-store, private');

		if (!Feature::instance()->isSigningProtocolEnabled())
		{
			$this->refuse(404, 'Signing protocol is disabled');

			return null;
		}

		$document = $this->container->getDocumentRepository()->getById($documentId);
		if ($document === null)
		{
			$this->refuse(404, 'Document not found');

			return null;
		}

		$position = ProtocolCursor::tryDecode($cursor);
		if ($cursor !== null && $cursor !== '' && $position === null)
		{
			$this->refuse(400, 'Field `cursor` is malformed');

			return null;
		}

		// the same refusal the page makes: a document without a snapshot is not described by a protocol
		if (!$this->container->getProtocolAvailabilityService()->isAvailableForDocument($document))
		{
			$this->refuse(404, 'Signing protocol is not available for this document');

			return null;
		}

		if (!$this->isLimitAcceptable($limit))
		{
			$this->refuse(400, 'Field `limit` is out of the accepted range');

			return null;
		}

		$page = $this->container->getProtocolReadService()->getByDocument(
			$document,
			new ProtocolReadOptions(
				cursor: $position,
				limit: $limit,
			),
		);

		return $page->toArray();
	}

	/**
	 * A page size out of the range is refused rather than trimmed to the bound: a client that asked for a
	 * thousand rows and got two hundred of them would read the answer as the whole document.
	 */
	private function isLimitAcceptable(int $limit): bool
	{
		return $limit >= 1 && $limit <= ProtocolReadOptions::MAX_LIMIT;
	}

	private function refuse(int $status, string $message): void
	{
		Main\Context::getCurrent()->getResponse()->setStatus($status);
		$this->addError(new Error($message));
	}
}
