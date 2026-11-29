<?php

namespace Bitrix\Sign\Service\Sign\Protocol;

use Bitrix\Sign\Item\Api\Document\ProtocolSignatureInfoRequest;
use Bitrix\Sign\Item\Protocol\MemberSignatureInfoCollection;
use Bitrix\Sign\Service\Api\Document\ProtocolSignatureInfoService;

/**
 * Supplies protocol rows with certificate/procuration requisites from the safe (wave 1: no disk cache).
 */
final class SignatureInfoProvider
{
	public function __construct(
		private readonly ProtocolSignatureInfoService $protocolSignatureInfoService,
		private readonly SignatureInfoClientFactory $clientFactory,
	)
	{
	}

	/**
	 * The endpoint of the safe answers about no more members than its own limit
	 * (SignSafe Config\Storage::DEFAULT_SIGNATURE_SNAPSHOT_MEMBER_UIDS_LIMIT, mirrored by the request item),
	 * while the printable view of the protocol asks about the whole document at once.
	 */
	private const MEMBER_UIDS_PER_REQUEST = ProtocolSignatureInfoRequest::MEMBER_UIDS_LIMIT;

	/**
	 * @param string[] $memberUids
	 * @param float|null $deadline absolute moment ({@see microtime()}) after which the safe is asked nothing more;
	 *        a request is never given a timeout longer than the time left before it
	 */
	public function getByMemberUids(
		string $documentUid,
		array $memberUids,
		?float $deadline = null,
	): MemberSignatureInfoCollection
	{
		$memberUids = array_values(array_unique(array_filter(
			$memberUids,
			static fn(mixed $uid): bool => is_string($uid) && $uid !== '',
		)));

		if ($documentUid === '' || $memberUids === [])
		{
			return MemberSignatureInfoCollection::emptyList();
		}

		$items = [];
		foreach (array_chunk($memberUids, self::MEMBER_UIDS_PER_REQUEST) as $memberUidsChunk)
		{
			$client = $this->resolveClient($deadline);
			// a half-filled protocol reads as "these members have no requisites", so a chunk that failed or
			// was never asked discards the whole answer
			if ($client === null)
			{
				return MemberSignatureInfoCollection::emptyList()->markSourceUnavailable();
			}

			$response = $client->list(new ProtocolSignatureInfoRequest($documentUid, $memberUidsChunk));
			if (!$response->isSuccess())
			{
				return MemberSignatureInfoCollection::emptyList()->markSourceUnavailable();
			}

			$items = array_merge($items, $response->items->toArray());
		}

		return MemberSignatureInfoCollection::fromArray($items);
	}

	/**
	 * The client whose timeout fits into the time left, or null once less than a second is left: the transport
	 * counts its timeouts in whole seconds and cannot wait for less.
	 */
	private function resolveClient(?float $deadline): ?ProtocolSignatureInfoService
	{
		if ($deadline === null)
		{
			return $this->protocolSignatureInfoService;
		}

		$secondsLeft = (int)floor($deadline - microtime(true));
		if ($secondsLeft < 1)
		{
			return null;
		}

		if ($secondsLeft >= ProtocolSignatureInfoService::REQUEST_TIMEOUT)
		{
			return $this->protocolSignatureInfoService;
		}

		return $this->clientFactory->create($secondsLeft);
	}
}
