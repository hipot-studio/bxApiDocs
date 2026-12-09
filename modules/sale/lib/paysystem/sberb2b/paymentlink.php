<?php

namespace Bitrix\Sale\PaySystem\SberB2b;

/**
 * Registered SBP B2B payment link as returned by POST /v1/sbp/payment-link/create.
 */
final class PaymentLink
{
	public const STATUS_ACTIVATED = 'ACTIVATED';

	public function __construct(
		public readonly string $id,
		public readonly string $status,
		public readonly string $qrcId,
		public readonly string $url,
		public readonly string $qrImageBase64,
		public readonly string $qrImageMediaType,
	)
	{
	}

	public static function fromResponse(array $response): self
	{
		$linkData = $response['responseEntity']['linkData'] ?? [];
		// The schema lists linkDataSbp both next to linkData and inside it.
		$sbpData = $response['responseEntity']['linkDataSbp'] ?? ($linkData['linkDataSbp'] ?? []);

		return new self(
			(string)($linkData['paymentLinkId'] ?? ''),
			(string)($linkData['status'] ?? ''),
			(string)($sbpData['qrcId'] ?? ''),
			(string)($sbpData['payload'] ?? ''),
			(string)($sbpData['image']['content'] ?? ''),
			(string)($sbpData['image']['mediaType'] ?? 'image/png'),
		);
	}

	public function isActive(): bool
	{
		return $this->status === self::STATUS_ACTIVATED && $this->url !== '';
	}
}
