<?php

namespace Bitrix\Sign\Service\Api\Document;

use Bitrix\Main;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sign\Item\Api\Document\ProtocolSignatureInfoRequest;
use Bitrix\Sign\Item\Api\Document\ProtocolSignatureInfoResponse;
use Bitrix\Sign\Item\Protocol\MemberSignatureInfo;
use Bitrix\Sign\Item\Protocol\MemberSignatureInfoCollection;
use Bitrix\Sign\Service;

/**
 * Client of API-02: signing requisites recorded by the service side.
 */
class ProtocolSignatureInfoService
{
	/**
	 * The protocol is opened by a click, so the shared 30 seconds default of ApiService would keep the
	 * page waiting for half a minute on an unavailable service. Only this client shortens its timeout,
	 * and it is applied both to connecting and to reading the response - the connect timeout alone
	 * leaves a stalled service holding the request for the default minute of the stream timeout.
	 */
	public const REQUEST_TIMEOUT = 5;

	private const ENDPOINT = 'v1/document.signing.snapshot.get/';

	private const MAX_REQUISITE_LENGTH = 128;

	private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/';

	public function __construct(private readonly Service\ApiService $api)
	{
	}

	public function list(ProtocolSignatureInfoRequest $request): ProtocolSignatureInfoResponse
	{
		$response = new ProtocolSignatureInfoResponse();

		$this->validateRequest($request, $response);
		if (!$response->isSuccess())
		{
			return $response;
		}

		$result = $this->api->post(
			self::ENDPOINT . rawurlencode($request->documentUid) . '/',
			$this->makePayload($request),
		);
		if (!$result->isSuccess())
		{
			// ALG-03 / ERR-006: transport failure, unknown_action and non-JSON all mean the source
			// is unavailable — never collapse them into empty dashes (ERR-004).
			$errors = $result->getErrors();
			$response->addErrors($errors === [] ? [new Main\Error('Request failed')] : $errors);

			return $response;
		}

		return $this->fillResponse($response, $result->getData());
	}

	private function validateRequest(
		ProtocolSignatureInfoRequest $request,
		ProtocolSignatureInfoResponse $response,
	): void
	{
		if ($request->documentUid === '')
		{
			$response->addError(new Main\Error('Request: field `documentUid` is empty'));
		}

		if ($request->memberUids === [])
		{
			$response->addError(new Main\Error('Request: field `memberUids` is empty'));
		}

		if (count($request->memberUids) > ProtocolSignatureInfoRequest::MEMBER_UIDS_LIMIT)
		{
			$response->addError(new Main\Error('Request: field `memberUids` exceeds the limit'));
		}

		foreach ($request->memberUids as $memberUid)
		{
			if (!is_string($memberUid) || $memberUid === '')
			{
				$response->addError(new Main\Error('Request: field `memberUids` has an empty item'));

				break;
			}
		}
	}

	private function makePayload(ProtocolSignatureInfoRequest $request): array
	{
		return [
			'memberUids' => array_values($request->memberUids),
		];
	}

	private function fillResponse(
		ProtocolSignatureInfoResponse $response,
		array $data,
	): ProtocolSignatureInfoResponse
	{
		$items = [];
		foreach ((array)($data['items'] ?? []) as $item)
		{
			if (!is_array($item))
			{
				continue;
			}

			$parsed = $this->makeItem($item);
			if ($parsed !== null)
			{
				$items[] = $parsed;
			}
		}

		$response->items = MemberSignatureInfoCollection::fromArray($items);

		return $response;
	}

	private function makeItem(array $item): ?MemberSignatureInfo
	{
		$memberUid = $item['memberUid'] ?? null;
		if (!is_string($memberUid) || $memberUid === '')
		{
			return null;
		}

		return new MemberSignatureInfo(
			memberUid: $memberUid,
			certSerial: $this->readString($item['certSerial'] ?? null),
			certValidFrom: $this->readDate($item['certValidFrom'] ?? null),
			certValidTo: $this->readDate($item['certValidTo'] ?? null),
			procNumber: $this->readString($item['procNumber'] ?? null),
			procDateStart: $this->readCalendarDate($item['procDateStart'] ?? null),
			procDateEnd: $this->readCalendarDate($item['procDateEnd'] ?? null),
		);
	}

	/**
	 * The answer of the service is an untrusted source: an overlong value would settle in the portal cache
	 * and in the printable page, so anything beyond a plausible requisite is dropped rather than trimmed.
	 */
	private function readString(mixed $value): ?string
	{
		if (!is_string($value) || $value === '' || mb_strlen($value) > self::MAX_REQUISITE_LENGTH)
		{
			return null;
		}

		return $value;
	}

	/**
	 * A value that is absent or not an ISO-8601 moment stays null and never becomes "now".
	 */
	private function readDate(mixed $value): ?DateTime
	{
		if (!is_string($value) || preg_match(self::DATE_PATTERN, $value) !== 1)
		{
			return null;
		}

		try
		{
			$parsed = new \DateTimeImmutable($value);
		}
		catch (\Throwable)
		{
			return null;
		}

		return DateTime::createFromTimestamp($parsed->getTimestamp());
	}

	/**
	 * A power of attorney is issued for a day, so its dates are calendar values in the form Y-m-d and are kept
	 * as such: read as a moment, the day would be shifted by the zone of every reader and the protocol would
	 * state a day the document does not.
	 *
	 * The service side is released on its own, so a version of it that still sends a moment is understood: the
	 * value was written as the midnight of the day, and the day of the portal zone is taken from it.
	 */
	private function readCalendarDate(mixed $value): ?string
	{
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1)
		{
			return $value;
		}

		if (preg_match(self::DATE_PATTERN, $value) !== 1)
		{
			return null;
		}

		try
		{
			$parsed = new \DateTimeImmutable($value);
		}
		catch (\Throwable)
		{
			return null;
		}

		return $parsed->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
	}
}
