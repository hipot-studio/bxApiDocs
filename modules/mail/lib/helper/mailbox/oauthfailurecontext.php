<?php

declare(strict_types=1);

namespace Bitrix\Mail\Helper\Mailbox;

final readonly class OAuthFailureContext
{
	public function __construct(
		public string $provider,
		public string $stage,
		public bool $transportFailure,
		public ?int $httpStatus,
		public ?string $oauthError,
		public ?int $microsoftCode,
		public bool $refreshRequired,
		public bool $refreshPresent,
		public bool $refreshSupported,
		public bool $providerRestricted,
	)
	{
	}
}
